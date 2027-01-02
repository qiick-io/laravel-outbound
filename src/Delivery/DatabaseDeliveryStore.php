<?php

declare(strict_types=1);

namespace Qiick\Outbound\Delivery;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\LazyCollection;
use InvalidArgumentException;
use Qiick\Outbound\Data\CollectionPageSizeData;
use Qiick\Outbound\Data\DeliveryCandidateData;
use Qiick\Outbound\Enums\OutboundTransportErrorKindEnum;
use Qiick\Outbound\Enums\WebhookAttemptStatusEnum;
use Qiick\Outbound\Enums\WebhookAttemptTriggerEnum;
use Qiick\Outbound\Enums\WebhookDeliveryStatusEnum;
use Qiick\Outbound\Enums\WebhookEndpointDisabledReasonEnum;
use Qiick\Outbound\Enums\WebhookExhaustedReasonEnum;
use Qiick\Outbound\Models\WebhookDelivery;
use Qiick\Outbound\Models\WebhookDeliveryAttempt;
use Qiick\Outbound\Models\WebhookEndpoint;
use Qiick\Outbound\Models\WebhookEndpointSecret;
use Qiick\Outbound\Models\WebhookSubscription;
use Qiick\Outbound\Retry\RetryPolicy;
use Qiick\Outbound\Webhooks\WebhookMessage;

/**
 * Reads and writes the delivery tables for {@see WebhookDeliveryCoordinator}.
 *
 * The tables are mandatory package tables, shipped as package migrations
 * rather than a schema each product copies, so this is the one store: there
 * is no storage interface to swap.
 *
 * Concurrency: a worker leases a delivery by setting `claimed_until`. The
 * per-endpoint limit counts the pending deliveries still leased, under a
 * lock on the endpoint row, so two workers cannot both take the last slot.
 * A crashed worker's lease simply expires. Query bindings are UTC, like
 * every date the package models store.
 *
 * @internal
 */
final class DatabaseDeliveryStore
{
    private const MAX_PAYLOAD_RETENTION_DAYS = 30;

    /** A delivery write can race with another worker or an erasure. */
    private const DELIVERY_TRANSACTION_ATTEMPTS = 3;

    /** Attempts are stored in an unsigned tiny integer. */
    private const MAX_STORED_ATTEMPTS = 255;

    /** Concurrency is stored in an unsigned small integer. */
    private const MAX_STORED_CONCURRENCY = 65_535;

    /** The worker's time account per fairness unit. */
    public const WORKER_TIME_TABLE = 'webhook_worker_time';

    /** The unit of endpoints without an organisation, scope value or creator. */
    private const UNOWNED_FAIRNESS_KEY = 'unowned';

    /** The worker time row whose `measured_at` holds when the slow lane opens again. */
    private const SLOW_LANE_KEY = 'lane:slow';

    private ?bool $hasNumericScopeColumn = null;

    /**
     * @param  string|null  $scopeColumn  `outbound.webhooks.scope_column`
     * @param  int  $payloadRetentionDays  `outbound.webhooks.payload_retention_days`
     * @param  int  $deliveryRetentionDays  `outbound.webhooks.delivery_retention_days`
     *
     * @throws InvalidArgumentException when the body retention is under a day
     *                                  or over 30, or the rows would outlast
     *                                  it less
     */
    public function __construct(
        private readonly ?string $scopeColumn,
        private readonly int $payloadRetentionDays,
        private readonly int $deliveryRetentionDays,
        private readonly int $maxAttempts,
        private readonly int $maxConcurrency,
        private readonly CollectionPageSizeData $collectionPageSize = new CollectionPageSizeData,
    ) {
        if ($payloadRetentionDays < 1) {
            throw new InvalidArgumentException('outbound.webhooks.payload_retention_days must be at least 1.');
        }

        if ($payloadRetentionDays > self::MAX_PAYLOAD_RETENTION_DAYS) {
            throw new InvalidArgumentException('outbound.webhooks.payload_retention_days must be at most 30.');
        }

        // A row deleted earlier would take its body with it before its time.
        if ($deliveryRetentionDays < $payloadRetentionDays) {
            throw new InvalidArgumentException('outbound.webhooks.delivery_retention_days must be at least outbound.webhooks.payload_retention_days.');
        }

        if ($maxAttempts < 1 || $maxAttempts > self::MAX_STORED_ATTEMPTS) {
            throw new InvalidArgumentException('outbound.webhooks.max_attempts must be between 1 and '.self::MAX_STORED_ATTEMPTS.'.');
        }

        if ($maxConcurrency < 1 || $maxConcurrency > self::MAX_STORED_CONCURRENCY) {
            throw new InvalidArgumentException('outbound.webhooks.max_concurrency must be between 1 and '.self::MAX_STORED_CONCURRENCY.'.');
        }
    }

    /** Apply the deployment ceiling before calculating and snapshotting the retry plan. */
    public function boundMaxAttempts(int $attempts): int
    {
        return max(1, min($attempts, $this->maxAttempts));
    }

    /**
     * Active endpoints subscribed to the type, or to every type, in the
     * organisation and the scope.
     *
     * The matching set is fixed by the highest id present when the iterator
     * starts, then walked in keyset pages of {@see CollectionPageSizeData}.
     * PostgreSQL Read Committed would otherwise let a later page see an
     * endpoint committed after the first page.
     *
     * @return LazyCollection<int, WebhookEndpoint>
     *
     * @throws InvalidArgumentException when a scope is given but no scope
     *                                  column is configured (the product
     *                                  would believe it scoped the fan-out),
     *                                  or when a numeric scope column gets a
     *                                  scope that is not an integer
     */
    public function subscribedEndpoints(string $eventType, ?string $scope, ?string $organisationId = null): LazyCollection
    {
        $endpointsQuery = WebhookEndpoint::query()
            ->where('webhook_endpoints.is_active', true)
            // SQLite treats an unqualified quoted name as a string when the column is missing.
            // Null reaches only instance-level endpoints: an event is never fanned out across organisations.
            ->where('webhook_endpoints.organisation_id', $organisationId)
            ->whereHas('subscriptions', function (Builder $subscriptionsQuery) use ($eventType): void {
                $subscriptionsQuery->whereIn('webhook_subscriptions.event_type', [$eventType, WebhookSubscription::ALL_EVENT_TYPES]);
            });

        if ($this->scopeColumn !== null) {
            $endpointsQuery->where($endpointsQuery->qualifyColumn($this->scopeColumn), $this->scopeKey($this->scopeColumn, $scope));
        } elseif ($scope !== null) {
            throw new InvalidArgumentException('A webhook scope needs outbound.webhooks.scope_column.');
        }

        $qualifiedKey = $endpointsQuery->getModel()->getQualifiedKeyName();
        $matchingIdCeiling = $endpointsQuery->clone()->max($qualifiedKey);

        if ($matchingIdCeiling === null) {
            return LazyCollection::empty();
        }

        return $endpointsQuery
            ->where($qualifiedKey, '<=', $matchingIdCeiling)
            ->orderBy($qualifiedKey)
            ->lazyById($this->collectionPageSize->rows, $qualifiedKey, 'id');
    }

    /**
     * Whether the database compares this `webhook_endpoints` column as a number.
     *
     * @throws InvalidArgumentException when the column does not exist
     */
    public static function isNumericEndpointColumn(string $column): bool
    {
        return preg_match(
            '/^(?:(?:tiny|small|medium|big)?int(?:eger)?[248]?|numeric|decimal|float[48]?|double|real|bool(?:ean)?|bit|year)$/i',
            (new WebhookEndpoint)->getConnection()->getSchemaBuilder()->getColumnType('webhook_endpoints', $column),
        ) === 1;
    }

    /**
     * The scope as the column compares it. MySQL and MariaDB read a string
     * compared with a number by its leading digits, so the UUID `019b…` would
     * reach the endpoints of project 19. Refused on every engine, so a test
     * run on SQLite shows the mistake too. The message carries no scope.
     *
     * @throws InvalidArgumentException when the column is numeric and the scope is not an integer
     */
    private function scopeKey(string $scopeColumn, ?string $scope): int|string|null
    {
        if ($scope === null) {
            return null;
        }

        $this->hasNumericScopeColumn ??= self::isNumericEndpointColumn($scopeColumn);

        if (! $this->hasNumericScopeColumn) {
            return $scope;
        }

        if ((string) (int) $scope !== $scope) {
            throw new InvalidArgumentException("The webhook scope must be an integer: webhook_endpoints.{$scopeColumn} is a numeric column. Pass the value that column stores.");
        }

        return (int) $scope;
    }

    /**
     * A pending delivery, due now. Its body is kept for the retention period.
     * A delivery about a named person keeps it until its longest possible
     * retry plan ends plus an hour for the worker's own schedule, up to 30
     * days after dispatch. One about nobody named never outlives the
     * configured retention. Prune exhausts a plan that outlasts its body.
     *
     * @return WebhookDelivery|null null when the endpoint already has this event
     *
     * @throws WebhookDeliveryStorageException when the row cannot be written
     */
    public function createDelivery(WebhookEndpoint $endpoint, WebhookMessage $message, string $rawBody, int $maxAttempts, int $retryPlanSeconds, ?string $subjectPublicId = null): ?WebhookDelivery
    {
        $now = CarbonImmutable::now('UTC');
        $expiresAt = $now->addDays($this->payloadRetentionDays);

        if ($subjectPublicId !== null) {
            $retryExpiresAt = $now->addSeconds($retryPlanSeconds)->addHour();
            $expiresAt = $expiresAt->max($retryExpiresAt)->min($now->addDays(self::MAX_PAYLOAD_RETENTION_DAYS));
        }

        $delivery = $endpoint->deliveries()->make([
            'event_id' => $message->id,
            'event_type' => $message->type,
            'occurred_at' => $message->timestamp,
            'payload_version' => $endpoint->payload_version,
            'max_attempts' => $maxAttempts,
        ])->usePayload($rawBody)->forceFill([
            'next_attempt_at' => $now,
            'subject_public_id' => $subjectPublicId,
            'organisation_id' => $endpoint->organisation_id,
            'payload_expires_at' => $expiresAt,
        ]);

        try {
            $delivery->save();
        } catch (DuplicateWebhookDeliveryException) {
            return null;
        }

        return $delivery;
    }

    /**
     * Interleave fairness units (organisation, scope value or endpoint)
     * before applying the run's attempt limit. A quiet unit must have a
     * candidate even when one older backlog spans many endpoints. Within a
     * unit, keep the oldest due first. A paused endpoint contributes
     * nothing, and with `$shouldSkipSlow` neither does one in the slow lane
     * (see {@see isInSlowLane()}). Nothing is leased here; {@see claim()}
     * still checks capacity and ownership.
     *
     * @return list<DeliveryCandidateData>
     */
    public function dueCandidates(int $limit, int $defaultMaxConcurrency, bool $shouldSkipSlow = false): array
    {
        $now = CarbonImmutable::now('UTC');

        // Examine endpoints in order of their oldest due delivery.
        $endpointsWithDueDeliveries = $this->claimable(WebhookDelivery::query(), $now)
            ->where('webhook_deliveries.next_attempt_at', '<=', $now)
            ->groupBy('webhook_deliveries.endpoint_id')
            ->select('webhook_deliveries.endpoint_id')
            ->selectRaw('min(next_attempt_at) as oldest_due_at');

        $dueEndpoints = WebhookEndpoint::query()
            ->joinSub($endpointsWithDueDeliveries, 'due', 'due.endpoint_id', '=', 'webhook_endpoints.id')
            ->where('webhook_endpoints.is_active', true)
            ->where(static fn (Builder $pauseQuery): Builder => $pauseQuery->whereNull('webhook_endpoints.paused_until')->orWhere('webhook_endpoints.paused_until', '<=', $now))
            ->select('webhook_endpoints.*', 'due.oldest_due_at')
            ->withCount(['deliveries as active_lease_count' => fn (Builder $deliveriesQuery): Builder => self::withActiveLease($deliveriesQuery, $now)]);

        // Rank only endpoints that could contribute a candidate. An
        // organisation with rate-limited or leased endpoints still gets its
        // first turn through the next endpoint with capacity.
        $requiredConcurrency = '(case when throttled_at is not null and active_lease_count > 0 then (active_lease_count + 1) * 2 else active_lease_count + 1 end)';
        $rankedEndpoints = WebhookEndpoint::withoutGlobalScopes()
            ->fromSub($dueEndpoints, 'webhook_endpoints')
            ->whereRaw("$requiredConcurrency <= ? and (max_concurrency >= $requiredConcurrency or (max_concurrency is null and $requiredConcurrency <= ?))", [$this->maxConcurrency, $defaultMaxConcurrency])
            ->where(static function (Builder $rateQuery) use ($now): void {
                $rateQuery->whereRaw('coalesce(rate_limit_per_minute, 0) <= 0')
                    ->orWhereColumn('rate_limit_per_minute', '>', 'rate_window_attempts')
                    ->orWhereNull('rate_window_started_at')
                    ->orWhere('rate_window_started_at', '<=', $now->subMinute());
            })
            ->select('webhook_endpoints.*')
            // Endpoints without an organisation rank on their own here; the
            // loop below groups them by scope value.
            ->selectRaw('row_number() over (partition by organisation_id, case when organisation_id is null then id end order by oldest_due_at, id) as organisation_turn');

        // Rotate first turns across runs as well, including runs with limit 1.
        // Consider endpoints whose backlog emptied on the previous turn.
        $organisationActivity = WebhookEndpoint::withTrashed()
            ->whereNotNull('organisation_id')
            ->select('organisation_id')
            ->selectRaw('max(case when last_failure_at is null or last_success_at > last_failure_at then last_success_at else last_failure_at end) as last_outcome_at')
            ->groupBy('organisation_id');

        // An endpoint without an organisation rotates by its own last outcome.
        // shortcut: a scope value with several endpoints rotates per endpoint,
        // not per scope; aggregate by scope if one scope should rotate as one.
        $lastOutcome = 'coalesce(activity.last_outcome_at, case when webhook_endpoints.last_failure_at is null or webhook_endpoints.last_success_at > webhook_endpoints.last_failure_at then webhook_endpoints.last_success_at else webhook_endpoints.last_failure_at end)';

        // A replica that has not seen a recent lease could crowd a free
        // endpoint out of the batch.
        $endpoints = WebhookEndpoint::onWriteConnection()
            ->fromSub($rankedEndpoints, 'webhook_endpoints')
            ->withoutGlobalScopes()
            ->leftJoinSub($organisationActivity, 'activity', 'activity.organisation_id', '=', 'webhook_endpoints.organisation_id')
            ->orderBy('webhook_endpoints.organisation_turn')
            ->orderByRaw("case when {$lastOutcome} is null then 0 else 1 end")
            ->orderByRaw($lastOutcome)
            ->orderBy('webhook_endpoints.oldest_due_at')
            ->orderBy('webhook_endpoints.id')
            ->select('webhook_endpoints.*')
            ->lazy();

        $deliveriesByOrganisation = [];
        // Up to $limit contributing endpoints per lane, so endpoints in the
        // slow lane, however many, never crowd healthy ones out of the batch.
        $laneRoom = ['fast' => $limit, 'slow' => $shouldSkipSlow ? 0 : $limit];
        // A unit's further endpoints wait until every unit had its first, so
        // one scope value with many endpoints cannot fill the batch either.
        $laterEndpoints = [];
        $slowEndpointIds = [];

        foreach ($endpoints as $endpoint) {
            // The rest of the scan could add only slow endpoints: stop, so a
            // large backlog is not streamed in full at every refill.
            if ($laneRoom['fast'] === 0) {
                break;
            }

            $lane = self::isInSlowLane($endpoint, $now) ? 'slow' : 'fast';

            // A full slow lane takes no further endpoint; the scan goes on for healthy ones.
            if ($laneRoom[$lane] === 0) {
                continue;
            }

            if ($lane === 'slow') {
                $slowEndpointIds[$endpoint->id] = $endpoint->id;
            }

            $organisationKey = $this->fairnessKeyOf($endpoint);

            if (isset($deliveriesByOrganisation[$organisationKey])) {
                // The second pass takes at most $limit of them.
                if (count($laterEndpoints) < $limit) {
                    $laterEndpoints[] = $endpoint;
                }

                continue;
            }

            if ($this->addDueDeliveries($deliveriesByOrganisation, $organisationKey, $endpoint, $now, $limit, $defaultMaxConcurrency)) {
                $laneRoom[$lane]--;
            }
        }

        $this->addLaterDueDeliveries($deliveriesByOrganisation, $laterEndpoints, $slowEndpointIds, $laneRoom, $now, $limit, $defaultMaxConcurrency);

        $candidatesByTurn = [];

        foreach ($deliveriesByOrganisation as $fairnessKey => $deliveries) {
            usort($deliveries, static fn (WebhookDelivery $first, WebhookDelivery $second): int => [$first->getRawOriginal('next_attempt_at'), $first->id] <=> [$second->getRawOriginal('next_attempt_at'), $second->id]);

            foreach ($deliveries as $turn => $delivery) {
                $candidatesByTurn[$turn][] = new DeliveryCandidateData(
                    $delivery->id,
                    $delivery->endpoint_id,
                    $fairnessKey,
                    $delivery->next_attempt_at?->getTimestamp() ?? $now->getTimestamp(),
                    isset($slowEndpointIds[$delivery->endpoint_id]),
                );
            }
        }

        // Every organisation contributes in turn order, so each turn is
        // inserted after the preceding turn the first time we encounter it.
        return array_merge(...$candidatesByTurn);
    }

    /**
     * @param  array<string, list<WebhookDelivery>>  $deliveriesByOrganisation
     * @return bool whether the endpoint contributed a delivery
     */
    private function addDueDeliveries(array &$deliveriesByOrganisation, string $fairnessKey, WebhookEndpoint $endpoint, CarbonImmutable $now, int $limit, int $defaultMaxConcurrency): bool
    {
        $deliveries = $this->dueForEndpoint($endpoint, $now, $limit, $defaultMaxConcurrency)->all();

        if ($deliveries !== []) {
            $deliveriesByOrganisation[$fairnessKey] = [...$deliveriesByOrganisation[$fairnessKey] ?? [], ...$deliveries];
        }

        return $deliveries !== [];
    }

    /**
     * The second pass: the due deliveries of further endpoints of units
     * that already have one, within the room left in each lane, read in one
     * query rather than one per endpoint.
     *
     * @param  array<string, list<WebhookDelivery>>  $deliveriesByOrganisation
     * @param  list<WebhookEndpoint>  $laterEndpoints
     * @param  array<int, int>  $slowEndpointIds
     * @param  array{fast: int, slow: int}  $laneRoom
     */
    private function addLaterDueDeliveries(array &$deliveriesByOrganisation, array $laterEndpoints, array $slowEndpointIds, array $laneRoom, CarbonImmutable $now, int $limit, int $defaultMaxConcurrency): void
    {
        $candidateLimits = [];

        foreach ($laterEndpoints as $endpoint) {
            $lane = isset($slowEndpointIds[$endpoint->id]) ? 'slow' : 'fast';

            // The ranked query already left out endpoints without a free slot or rate window.
            if ($laneRoom[$lane] > 0) {
                $candidateLimits[$endpoint->id] = [$endpoint, $this->candidateLimitOf($endpoint, $now, $limit, $defaultMaxConcurrency)];
                $laneRoom[$lane]--;
            }
        }

        if ($candidateLimits === []) {
            return;
        }

        $dueByEndpoint = $this->claimable(WebhookDelivery::onWriteConnection(), $now)
            ->whereIn('endpoint_id', array_keys($candidateLimits))
            ->where('next_attempt_at', '<=', $now)
            ->select('id', 'endpoint_id', 'next_attempt_at')
            ->selectRaw('row_number() over (partition by endpoint_id order by next_attempt_at, id) as endpoint_turn');

        $deliveries = WebhookDelivery::onWriteConnection()
            ->withoutGlobalScopes()
            ->fromSub($dueByEndpoint, 'webhook_deliveries')
            // No endpoint may contribute more than $limit; each one's own limit is applied below.
            ->where('endpoint_turn', '<=', $limit)
            ->get(['id', 'endpoint_id', 'next_attempt_at', 'endpoint_turn']);

        foreach ($deliveries as $delivery) {
            [$endpoint, $candidateLimit] = $candidateLimits[$delivery->endpoint_id];

            if ($delivery->getAttribute('endpoint_turn') <= $candidateLimit) {
                $deliveriesByOrganisation[$this->fairnessKeyOf($endpoint)][] = $delivery;
            }
        }
    }

    /**
     * The unit the worker shares its time by: the organisation, else the
     * scope value, else the user who created the endpoint, else the one
     * unit of all endpoints with none of them. Endpoints without an
     * organisation never share an organisation's unit, and many endpoints
     * without an owner never form many units.
     */
    private function fairnessKeyOf(WebhookEndpoint $endpoint): string
    {
        if ($endpoint->organisation_id !== null) {
            return 'organisation:'.$endpoint->organisation_id;
        }

        $scope = $this->scopeColumn === null ? null : $endpoint->getAttribute($this->scopeColumn);

        if (is_scalar($scope)) {
            return 'scope:'.$scope;
        }

        return $endpoint->created_by !== null ? 'creator:'.$endpoint->created_by : self::UNOWNED_FAIRNESS_KEY;
    }

    /**
     * Each unit's worker time over about the last ten minutes, in
     * milliseconds: the current window plus the previous one in proportion
     * to the part of it still inside those ten minutes. A unit without an
     * account has 0.
     *
     * @param  list<string>  $fairnessKeys
     * @return array<string, int>
     */
    public function workerTimeOf(array $fairnessKeys, CarbonImmutable $now): array
    {
        $windowStart = self::workerTimeWindowStart($now);
        $previousShare = 1 - ($now->getTimestamp() - $windowStart) / self::workerTimeWindowSeconds();
        $windowsByKey = [];

        foreach ($fairnessKeys as $fairnessKey) {
            $windowsByKey[self::workerTimeKey($windowStart, $fairnessKey)] = [$fairnessKey, 1];
            $windowsByKey[self::workerTimeKey($windowStart - self::workerTimeWindowSeconds(), $fairnessKey)] = [$fairnessKey, $previousShare];
        }

        $workerTime = array_fill_keys($fairnessKeys, 0.0);

        foreach ($this->workerTimeTable()->useWritePdo()->whereIn('fairness_key', array_keys($windowsByKey))->get() as $account) {
            /** @var object{fairness_key: string, used_milliseconds: int|numeric-string} $account */
            [$fairnessKey, $share] = $windowsByKey[$account->fairness_key];
            $workerTime[$fairnessKey] += $account->used_milliseconds * $share;
        }

        return array_map(static fn (float $milliseconds): int => (int) round($milliseconds), $workerTime);
    }

    /**
     * Delete the windows no worker reads any more (older than the previous
     * one), rows of earlier versions without a window, and a slow-lane time
     * that has long passed.
     */
    public function deleteIdleWorkerTime(CarbonImmutable $now): int
    {
        return $this->workerTimeTable()
            ->where('measured_at', '<', $now->subSeconds(2 * self::workerTimeWindowSeconds())->format('Y-m-d H:i:s'))
            ->delete();
    }

    /**
     * Add one send's worker time to its unit's current window. Each write is
     * one relative UPDATE on the primary key, which every engine applies
     * atomically, so parallel workers add up instead of overwriting each
     * other. The first write of a window creates the row and deletes the
     * unit's window before the previous one.
     */
    public function recordWorkerTime(string $fairnessKey, int $usedMilliseconds, CarbonImmutable $now): void
    {
        // MySQL reports an unchanged row as not affected.
        if ($usedMilliseconds < 1) {
            return;
        }

        $windowStart = self::workerTimeWindowStart($now);
        $key = self::workerTimeKey($windowStart, $fairnessKey);

        if ($this->workerTimeTable()->where('fairness_key', $key)->increment('used_milliseconds', $usedMilliseconds) > 0) {
            return;
        }

        $this->createWorkerTimeRow($key, CarbonImmutable::createFromTimestampUTC($windowStart)->format('Y-m-d H:i:s'));
        $this->workerTimeTable()->where('fairness_key', $key)->increment('used_milliseconds', $usedMilliseconds);
        $this->workerTimeTable()->where('fairness_key', self::workerTimeKey($windowStart - 2 * self::workerTimeWindowSeconds(), $fairnessKey))->delete();
    }

    /**
     * When the next slow-lane send may go ahead of healthy work, shared by
     * every worker; null when no worker has closed the lane.
     */
    public function slowLaneOpensAt(): ?CarbonImmutable
    {
        $opensAt = $this->workerTimeTable()->useWritePdo()->where('fairness_key', hash('sha256', self::SLOW_LANE_KEY))->value('measured_at');

        return is_string($opensAt) ? CarbonImmutable::parse($opensAt, 'UTC') : null;
    }

    /** Keep healthy work first until `$opensAt`; the time never moves backwards. */
    public function closeSlowLaneUntil(CarbonImmutable $opensAt): void
    {
        $key = hash('sha256', self::SLOW_LANE_KEY);
        $measuredAt = $opensAt->utc()->format('Y-m-d H:i:s');

        // Slow-lane sends are rare: two statements each, no read.
        $this->createWorkerTimeRow($key, $measuredAt);
        $this->workerTimeTable()->where('fairness_key', $key)->where('measured_at', '<', $measuredAt)->update(['measured_at' => $measuredAt]);
    }

    /** An empty row; nothing when it exists, without an error that would abort a PostgreSQL transaction. */
    private function createWorkerTimeRow(string $key, string $measuredAt): void
    {
        $this->workerTimeTable()->insertOrIgnore(['fairness_key' => $key, 'used_milliseconds' => 0, 'measured_at' => $measuredAt]);
    }

    /*
     * The values below are methods rather than constants, as elsewhere in
     * this class: a constant's lines have no coverage for the mutation gate.
     */

    /** An attempt this long (whatever its outcome) is slow and strikes its endpoint. */
    public static function slowSendMilliseconds(): int
    {
        return 2_000;
    }

    /** The first pause after a timeout; each further strike doubles it. */
    private static function pauseBaseSeconds(): int
    {
        return 30;
    }

    /** Caps the pause at 32 minutes, so auto-disable is still reached within hours. */
    private static function maxSlowStrikes(): int
    {
        return 7;
    }

    /** A strike lapses an hour after the endpoint's last pause or slow attempt. */
    private static function strikeLapseSeconds(): int
    {
        return 3_600;
    }

    /** Worker time is added up per unit in clock-aligned ten-minute windows. */
    private static function workerTimeWindowSeconds(): int
    {
        return 600;
    }

    private function workerTimeTable(): QueryBuilder
    {
        return (new WebhookEndpoint)->getConnection()->table(self::WORKER_TIME_TABLE);
    }

    /** Windows are aligned to the clock, so all workers agree on them. */
    private static function workerTimeWindowStart(CarbonImmutable $now): int
    {
        $timestamp = $now->getTimestamp();

        return $timestamp - $timestamp % self::workerTimeWindowSeconds();
    }

    private static function workerTimeKey(int $windowStart, string $fairnessKey): string
    {
        return hash('sha256', $windowStart.'|'.$fairnessKey);
    }

    /**
     * Strikes left after one lapses for each full hour since the endpoint's
     * last pause or slow attempt. Only time clears them: a fast answer does
     * not, so an endpoint cannot buy its standing back with cheap answers.
     */
    private static function effectiveSlowStrikes(WebhookEndpoint $endpoint, CarbonImmutable $now): int
    {
        if ($endpoint->paused_until === null) {
            return $endpoint->slow_strikes;
        }

        // A pause never ends more than 32 minutes ahead, so an hour cannot be negative.
        $lapsedStrikes = intdiv($now->getTimestamp() - $endpoint->paused_until->getTimestamp(), self::strikeLapseSeconds());

        return max(0, $endpoint->slow_strikes - $lapsedStrikes);
    }

    /**
     * An endpoint with a strike, or that never answered with a success yet,
     * is in the slow lane: its sends may take a fifth of the worker's time
     * while healthy work is due.
     */
    private static function isInSlowLane(WebhookEndpoint $endpoint, CarbonImmutable $now): bool
    {
        return $endpoint->last_success_at === null || self::effectiveSlowStrikes($endpoint, $now) > 0;
    }

    /**
     * The strike and pause an attempt adds, under the endpoint lock. A slow
     * attempt strikes; a timeout also pauses the endpoint for 30 s, doubling
     * with each strike. An attempt that started before the stored pause
     * ended adds nothing, so sends that failed together count once.
     *
     * @return array{slow_strikes?: int, paused_until?: CarbonImmutable}
     */
    private static function slowStandingChanges(WebhookEndpoint $endpoint, ?string $errorCode, int $durationMilliseconds, CarbonImmutable $attemptedAt, CarbonImmutable $now): array
    {
        $isSlow = $durationMilliseconds >= self::slowSendMilliseconds();
        // A stalled name server is in the endpoint owner's hands too.
        $isTimedOut = $errorCode === OutboundTransportErrorKindEnum::Timeout->value || ($errorCode === 'dns' && $isSlow);

        if (! $isSlow && ! $isTimedOut) {
            return [];
        }

        if ($endpoint->paused_until !== null && $attemptedAt->lessThan($endpoint->paused_until)) {
            return [];
        }

        $strikes = min(self::maxSlowStrikes(), self::effectiveSlowStrikes($endpoint, $now) + 1);

        return [
            'slow_strikes' => $strikes,
            'paused_until' => $isTimedOut ? $now->addSeconds(self::pauseBaseSeconds() * 2 ** ($strikes - 1)) : $now,
        ];
    }

    /**
     * End a pause early (a manual redelivery: the owner may have fixed their
     * receiver). The strikes stay, so the next send is in the slow lane.
     */
    public function endPause(int $endpointId): void
    {
        $now = CarbonImmutable::now('UTC');

        WebhookEndpoint::withTrashed()->whereKey($endpointId)->where('paused_until', '>', $now)->update(['paused_until' => $now]);
    }

    /**
     * The candidate scan uses the same slot and rate window rules as claim().
     *
     * @return Collection<int, WebhookDelivery>
     */
    private function dueForEndpoint(WebhookEndpoint $endpoint, CarbonImmutable $now, int $limit, int $defaultMaxConcurrency): Collection
    {
        $candidateLimit = $this->candidateLimitOf($endpoint, $now, $limit, $defaultMaxConcurrency);

        if ($candidateLimit < 1) {
            return new Collection;
        }

        return $this->claimable(WebhookDelivery::onWriteConnection(), $now)
            ->where('endpoint_id', $endpoint->id)
            ->where('next_attempt_at', '<=', $now)
            ->orderBy('next_attempt_at')
            ->orderBy('id')
            ->limit($candidateLimit)
            ->get(['id', 'endpoint_id', 'next_attempt_at']);
    }

    /** The deliveries an endpoint may still contribute: its free slots and rate window. */
    private function candidateLimitOf(WebhookEndpoint $endpoint, CarbonImmutable $now, int $limit, int $defaultMaxConcurrency): int
    {
        /** @var int $activeLeaseCount */
        $activeLeaseCount = $endpoint->getAttribute('active_lease_count');
        $freeSlots = $this->concurrencyOf($endpoint, $defaultMaxConcurrency) - $activeLeaseCount;

        return min($limit, $freeSlots, self::attemptsLeftInWindow($endpoint, $now) ?? $limit);
    }

    /**
     * Lease one delivery for one send, with its endpoint loaded, or null when
     * it is no longer due, another worker holds it, its endpoint is disabled
     * or deleted or has moved to another organisation since the dispatch, or
     * the endpoint is paused or has no free slot. The endpoint row is locked
     * while the slots are counted, so two workers cannot both take the last.
     */
    public function claim(int $deliveryId, int $leaseSeconds, int $defaultMaxConcurrency): ?WebhookDelivery
    {
        // Resolve the endpoint before opening the transaction. An unlocked
        // subquery in the endpoint lock can open an InnoDB snapshot while
        // another worker still holds the slot.
        $endpointId = WebhookDelivery::onWriteConnection()->whereKey($deliveryId)->value('endpoint_id');

        if ($endpointId === null) {
            return null;
        }

        /** @var WebhookDelivery|null $claimedDelivery Laravel 12 types transaction() as mixed. */
        $claimedDelivery = WebhookDelivery::query()->getConnection()->transaction(function () use ($endpointId, $deliveryId, $leaseSeconds, $defaultMaxConcurrency): ?WebhookDelivery {
            $endpoint = WebhookEndpoint::query()
                ->whereKey($endpointId)
                ->where('is_active', true)
                ->lockForUpdate()
                ->first();

            if ($endpoint === null) {
                return null;
            }

            $now = CarbonImmutable::now('UTC');
            $concurrency = $this->concurrencyOf($endpoint, $defaultMaxConcurrency);
            $attemptsLeft = self::attemptsLeftInWindow($endpoint, $now);

            if ($concurrency === 0 || $attemptsLeft === 0 || $endpoint->paused_until?->greaterThan($now) === true) {
                return null;
            }

            // This first snapshot read sees the leases committed by the
            // previous endpoint lock holder. Capacity checks need no locks
            // on the deliveries themselves.
            $lastSlotLease = self::withActiveLease(WebhookDelivery::query(), $now)
                ->where('endpoint_id', $endpoint->id)
                ->offset($concurrency - 1)
                ->first(['id']);

            if ($lastSlotLease !== null) {
                return null;
            }

            $isNewWindow = self::isNewWindow($endpoint, $now);

            $leasedRows = $this->claimable(WebhookDelivery::query()->whereKey($deliveryId), $now)
                ->where('endpoint_id', $endpoint->id)
                ->where('next_attempt_at', '<=', $now)
                // The asker this attempt is for, on the row where the eraser
                // can still unlink them while the attempt is on the wire.
                ->update([
                    'claimed_until' => $now->addSeconds($leaseSeconds),
                    'claimed_triggered_by' => WebhookDelivery::query()->getQuery()->raw('next_attempt_triggered_by'),
                ]);

            if ($leasedRows !== 1) {
                return null;
            }

            // Only a limited endpoint counts its window.
            if ($attemptsLeft !== null) {
                WebhookEndpoint::withTrashed()->whereKey($endpoint->id)->update([
                    'rate_window_started_at' => $isNewWindow ? $now : $endpoint->rate_window_started_at,
                    'rate_window_attempts' => ($isNewWindow ? 0 : $endpoint->rate_window_attempts) + 1,
                ]);
            }

            return WebhookDelivery::query()->findOrFail($deliveryId)->setRelation('endpoint', $endpoint);
        }, attempts: self::DELIVERY_TRANSACTION_ATTEMPTS);

        return $claimedDelivery;
    }

    /**
     * Whether the claim may still be sent: the worker holds the current lease,
     * and the pending delivery still has a live body in its organisation. Read
     * from the writer rather than from a model claimed earlier: a lagging read
     * replica could still show a cancel or an organisation move as not done.
     */
    public function isSendable(WebhookDelivery $delivery): bool
    {
        $now = CarbonImmutable::now('UTC');

        return $delivery->claimed_until?->gt($now) === true && $this->hasLiveClaim($delivery, $now);
    }

    /**
     * An overdue worker can record a refusal only if its lease version is
     * still current and the delivery is still eligible.
     */
    public function hasOwnedExpiredClaim(WebhookDelivery $delivery): bool
    {
        $now = CarbonImmutable::now('UTC');

        return $delivery->claimed_until?->lte($now) === true && $this->hasLiveClaim($delivery, $now);
    }

    private function hasLiveClaim(WebhookDelivery $delivery, CarbonImmutable $now): bool
    {
        return self::withEndpointInItsOrganisation(WebhookDelivery::onWriteConnection())
            ->whereKey($delivery->id)
            ->where('status', WebhookDeliveryStatusEnum::Pending->value)
            ->where('claimed_until', $delivery->claimed_until)
            ->whereNotNull('payload')
            ->where('payload_expires_at', '>', $now)
            ->exists();
    }

    /**
     * Record one attempt and its outcome, and move the endpoint's failure
     * streak, in one transaction. Only the worker with the current lease
     * can record the result, even if a replacement has yet to record its own.
     *
     * @param  array<string, mixed>  $attemptAttributes
     * @param  array<string, mixed>  $deliveryChanges
     * @param  bool  $isReceiverOutcome  false for a refusal on the package's side
     *                                   (signing, SSRF guard, internal error):
     *                                   it says nothing about the receiver, so
     *                                   the streak stays as it is
     * @param  bool  $shouldRequireLiveDelivery  a preparation refusal only counts while it can still be retried
     * @return bool whether the attempt was recorded
     */
    public function recordAttempt(WebhookDelivery $delivery, array $attemptAttributes, array $deliveryChanges, bool $isSuccess, bool $isReceiverOutcome, bool $shouldRequireLiveDelivery = false): bool
    {
        /** @var bool $isRecorded Laravel 12 types transaction() as mixed. */
        $isRecorded = WebhookDelivery::query()->getConnection()->transaction(function () use ($delivery, $attemptAttributes, $deliveryChanges, $isSuccess, $isReceiverOutcome, $shouldRequireLiveDelivery): bool {
            // Claims take the endpoint lock first. Match that order when
            // recording an attempt and updating the endpoint's streak.
            $endpoint = WebhookEndpoint::withTrashed()->whereKey($delivery->endpoint_id)->lockForUpdate()->first(['consecutive_failures', 'slow_strikes', 'paused_until']);

            // Purged while the attempt was on the wire, with its deliveries.
            if ($endpoint === null) {
                return false;
            }

            // A replacement sets a later deadline. Lock only if the lease
            // version still matches, even if its owner finished after expiry.
            $storedDelivery = WebhookDelivery::query()
                ->whereKey($delivery->id)
                ->whereNotNull('claimed_until')
                ->where('claimed_until', $delivery->claimed_until)
                ->lockForUpdate()
                ->first();

            // Gone, taken over, or recorded by another worker.
            if ($storedDelivery?->attempts_count !== $delivery->attempts_count) {
                return false;
            }

            // Cancelled while it was sent (the eraser cancels a person's
            // pending deliveries): it stays cancelled, with no attempt row.
            if ($storedDelivery->status === WebhookDeliveryStatusEnum::Cancelled) {
                return false;
            }

            if ($shouldRequireLiveDelivery && ! $this->hasLiveClaim($delivery, CarbonImmutable::now('UTC'))) {
                return false;
            }

            // A redelivery asked for while this attempt was on the wire: the
            // worker claimed the delivery without it, so recording must not
            // clear it. The request count, not the trigger or the user, tells
            // it apart: the same user can ask twice.
            $redeliveryAskedMeanwhile = $storedDelivery->redelivery_requests !== $delivery->redelivery_requests;
            $askedTrigger = $storedDelivery->next_attempt_trigger;
            $askedBy = $storedDelivery->next_attempt_triggered_by;

            // The asker the claim recorded, as the row holds it now: the
            // eraser nulls it when it unlinks them while the attempt is on
            // the wire, so an unlinked asker is never written back.
            $attemptAttributes['triggered_by'] = $storedDelivery->claimed_triggered_by;

            $httpStatus = $attemptAttributes['http_status'] ?? null;
            $isOverloaded = $isReceiverOutcome && (
                RetryPolicy::isOverloadStatus(is_int($httpStatus) ? $httpStatus : null)
                || (
                    ($attemptAttributes['error_code'] ?? null) === OutboundTransportErrorKindEnum::Timeout->value
                    && $endpoint->consecutive_failures > 0
                    && $this->hasPreviousTimeout($delivery->endpoint_id)
                )
            );

            $storedDelivery->attempts()->make()->forceFill($attemptAttributes)->save();
            $storedDelivery->forceFill([
                ...$deliveryChanges,
                'attempts_count' => $delivery->attempts_count + 1,
                'claimed_until' => null,
                'claimed_triggered_by' => null,
            ])->save();

            $errorCode = $attemptAttributes['error_code'] ?? null;
            $durationMilliseconds = $attemptAttributes['duration_ms'] ?? null;
            $attemptedAt = $attemptAttributes['attempted_at'] ?? null;
            // An attempt without its duration (as written by tests) says nothing about speed.
            $standingChanges = is_int($durationMilliseconds) && $attemptedAt instanceof CarbonImmutable
                ? self::slowStandingChanges($endpoint, is_string($errorCode) ? $errorCode : null, $durationMilliseconds, $attemptedAt, CarbonImmutable::now('UTC'))
                : [];

            if ($isReceiverOutcome) {
                $this->moveFailureStreak($delivery->endpoint_id, $isSuccess, $isOverloaded, $standingChanges);
            } elseif ($standingChanges !== []) {
                WebhookEndpoint::withTrashed()->whereKey($delivery->endpoint_id)->update($standingChanges);
            }

            if ($redeliveryAskedMeanwhile && $askedTrigger !== null) {
                $this->scheduleRedelivery(WebhookDelivery::query()->whereKey($delivery->id), $askedTrigger, $askedBy);
            }

            return true;
        }, attempts: self::DELIVERY_TRANSACTION_ATTEMPTS);

        return $isRecorded;
    }

    /**
     * Switch an active endpoint off. Only one caller wins, so the disable is
     * reported once. An automatic disable also requires the streak it was
     * decided on to be there still, in the same statement: a success another
     * worker recorded meanwhile cancels it.
     *
     * @param  array{minConsecutiveFailures: int, failingSinceAtLatest: CarbonImmutable|null}|null  $streakStillRequired
     * @return bool whether this call disabled it
     */
    public function disableEndpoint(int $endpointId, WebhookEndpointDisabledReasonEnum $reason, CarbonImmutable $disabledAt, ?array $streakStillRequired = null): bool
    {
        $endpointQuery = WebhookEndpoint::withTrashed()->whereKey($endpointId)->where('is_active', true);

        if ($streakStillRequired !== null) {
            $endpointQuery->where('consecutive_failures', '>=', $streakStillRequired['minConsecutiveFailures']);

            if ($streakStillRequired['failingSinceAtLatest'] !== null) {
                $endpointQuery->where('failing_since', '<=', $streakStillRequired['failingSinceAtLatest']->utc());
            }
        }

        return $endpointQuery->update([
            'is_active' => false,
            'disabled_at' => $disabledAt->utc(),
            'disabled_reason' => $reason->value,
        ]) === 1;
    }

    /**
     * Switch a disabled endpoint back on with a clean failure streak, so the
     * next failure does not disable it again at once. Its pending deliveries
     * resume on their schedule.
     *
     * @return bool whether this call enabled it
     */
    public function enableEndpoint(int $endpointId): bool
    {
        return WebhookEndpoint::query()->whereKey($endpointId)->where('is_active', false)->update([
            'is_active' => true,
            'disabled_at' => null,
            'disabled_reason' => null,
            'consecutive_failures' => 0,
            'failing_since' => null,
            'slow_strikes' => 0,
            'paused_until' => null,
        ]) === 1;
    }

    /**
     * Delete the endpoint for good, with its deliveries, attempts, secrets and
     * subscriptions. The soft delete comes first: it stops new deliveries and
     * claims while the deliveries go in blocks of 500. An attempt on the wire
     * finishes at the receiver and is not recorded.
     *
     * @return bool false when the endpoint no longer exists
     */
    public function purgeEndpoint(int $endpointId): bool
    {
        WebhookEndpoint::query()->whereKey($endpointId)->delete();

        do {
            $deliveryIds = WebhookDelivery::query()->where('endpoint_id', $endpointId)->orderBy('id')->limit(500)->pluck('id')->all();
            WebhookDelivery::query()->whereKey($deliveryIds)->delete();
        } while (count($deliveryIds) === 500);

        /** @var bool $isPurged Laravel 12 types transaction() as mixed. */
        $isPurged = WebhookEndpoint::query()->getConnection()->transaction(function () use ($endpointId): bool {
            $endpoint = WebhookEndpoint::withTrashed()->whereKey($endpointId)->lockForUpdate()->first();

            if ($endpoint === null) {
                return false;
            }

            // A dispatch that read the endpoint before the soft delete can
            // have stored one more delivery.
            WebhookDelivery::query()->where('endpoint_id', $endpointId)->delete();
            WebhookEndpointSecret::query()->where('endpoint_id', $endpointId)->delete();

            return $endpoint->forceDelete() === true;
        }, attempts: self::DELIVERY_TRANSACTION_ATTEMPTS);

        return $isPurged;
    }

    /**
     * Schedule the deliveries the query selects whose endpoint is still in
     * their organisation for an attempt now, marked
     * with the trigger and the user the worker records on it. A settled
     * delivery (delivered, exhausted, refused, cancelled) is pending again
     * with exactly one more attempt: if it fails, the delivery is exhausted
     * again rather than starting a new schedule. A pending one keeps its
     * schedule; only its next attempt comes sooner.
     *
     * @param  Builder<WebhookDelivery>  $deliveriesQuery
     * @return int the deliveries scheduled
     */
    public function scheduleRedelivery(Builder $deliveriesQuery, WebhookAttemptTriggerEnum $trigger, ?int $triggeredBy): int
    {
        $redeliveryRequest = [
            'next_attempt_at' => CarbonImmutable::now('UTC'),
            'next_attempt_trigger' => $trigger->value,
            'next_attempt_triggered_by' => $triggeredBy,
            'redelivery_requests' => WebhookDelivery::query()->getQuery()->raw('redelivery_requests + 1'),
        ];

        // Never a delivery whose endpoint has since moved to another organisation.
        $deliveriesQuery = self::withEndpointInItsOrganisation($deliveriesQuery);

        /** @var int $scheduledCount Laravel 12 types transaction() as mixed. */
        $scheduledCount = WebhookDelivery::query()->getConnection()->transaction(function () use ($deliveriesQuery, $redeliveryRequest): int {
            $pendingCount = $deliveriesQuery->clone()
                ->where('status', WebhookDeliveryStatusEnum::Pending->value)
                ->update($redeliveryRequest);
            $settledCount = $deliveriesQuery->clone()
                ->where('status', '!=', WebhookDeliveryStatusEnum::Pending->value)
                ->update([
                    ...$redeliveryRequest,
                    'status' => WebhookDeliveryStatusEnum::Pending->value,
                    'exhausted_reason' => null,
                    'max_attempts' => WebhookDelivery::query()->getQuery()->raw('attempts_count + 1'),
                ]);

            return $pendingCount + $settledCount;
        }, attempts: self::DELIVERY_TRANSACTION_ATTEMPTS);

        return $scheduledCount;
    }

    /**
     * Clear every body whose retention has ended, keeping `payload_hash` and
     * `payload_bytes`, so a body can still be verified and deduplicated
     * after its personal data is gone. A delivery a worker is sending
     * keeps its body until its lease ends. A pending delivery can no longer
     * be signed without its body, so it is exhausted (`payload_expired`).
     * Works in blocks of 500, each its own short transaction, so a large
     * backlog never holds the table the worker writes to.
     *
     * @return int the bodies cleared
     */
    public function pruneExpiredPayloads(?CarbonImmutable $now = null): int
    {
        $now ??= CarbonImmutable::now('UTC');
        $prunedCount = 0;

        do {
            $expiredBlock = $this->expiredPayloads($now)
                ->orderBy('id')
                ->limit(500)
                ->get(['id', 'status']);
            $pendingIds = $expiredBlock->filter(static fn (WebhookDelivery $delivery): bool => $delivery->status === WebhookDeliveryStatusEnum::Pending)->modelKeys();
            $settledIds = $expiredBlock->reject(static fn (WebhookDelivery $delivery): bool => $delivery->status === WebhookDeliveryStatusEnum::Pending)->modelKeys();

            WebhookDelivery::query()->getConnection()->transaction(function () use ($pendingIds, $settledIds): void {
                if ($pendingIds !== []) {
                    WebhookDelivery::query()->whereKey($pendingIds)->update([
                        'payload' => null,
                        'status' => WebhookDeliveryStatusEnum::Exhausted->value,
                        'exhausted_reason' => WebhookExhaustedReasonEnum::PayloadExpired->value,
                        'next_attempt_at' => null,
                        'next_attempt_trigger' => null,
                        'next_attempt_triggered_by' => null,
                    ]);
                }

                if ($settledIds !== []) {
                    WebhookDelivery::query()->whereKey($settledIds)->update(['payload' => null]);
                }
            });
            $prunedCount += $expiredBlock->count();
        } while ($expiredBlock->count() === 500);

        return $prunedCount;
    }

    /**
     * Delete settled deliveries created `delivery_retention_days` ago or
     * more, with their attempts (cascade). Pending ones are kept: they still
     * have attempts to make. So are rows whose body has not expired: a long
     * retry plan can keep a body past `delivery_retention_days`, and until
     * then it can still be redelivered. Works in blocks of 500.
     *
     * @return int the deliveries deleted
     */
    public function deleteExpiredDeliveries(?CarbonImmutable $now = null): int
    {
        $now ??= CarbonImmutable::now('UTC');
        $deletedCount = 0;

        do {
            $expiredIds = $this->expiredDeliveries($now)
                ->where('status', '!=', WebhookDeliveryStatusEnum::Pending->value)
                ->orderBy('id')
                ->limit(500)
                ->pluck('id')
                ->all();
            WebhookDelivery::query()->whereKey($expiredIds)->delete();
            $deletedCount += count($expiredIds);
        } while (count($expiredIds) === 500);

        return $deletedCount;
    }

    /**
     * What pruneExpiredPayloads() then deleteExpiredDeliveries() at the same
     * `$now` would change, changing nothing (`outbound:prune-deliveries --dry-run`).
     * A pending delivery whose body expired counts as deleted when it is old
     * enough: the prune exhausts it first.
     *
     * @return array{payloads: int, deliveries: int}
     */
    public function countExpired(?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now('UTC');

        return [
            'payloads' => $this->expiredPayloads($now)->count(),
            'deliveries' => $this->expiredDeliveries($now)
                ->where(function (Builder $settledQuery) use ($now): void {
                    $settledQuery->where('status', '!=', WebhookDeliveryStatusEnum::Pending->value)
                        ->orWhere(fn (Builder $pendingQuery): Builder => self::withoutLease($pendingQuery->whereNotNull('payload'), $now));
                })
                ->count(),
        ];
    }

    /**
     * Deliveries whose body's retention ended and that no worker is sending.
     *
     * @return Builder<WebhookDelivery>
     */
    private function expiredPayloads(CarbonImmutable $now): Builder
    {
        return self::withoutLease(WebhookDelivery::query(), $now)
            ->whereNotNull('payload')
            ->where('payload_expires_at', '<=', $now);
    }

    /**
     * Deliveries past `delivery_retention_days` whose body has expired too,
     * whatever their status.
     *
     * @return Builder<WebhookDelivery>
     */
    private function expiredDeliveries(CarbonImmutable $now): Builder
    {
        return WebhookDelivery::query()
            ->where('created_at', '<=', $now->subDays($this->deliveryRetentionDays))
            ->where('payload_expires_at', '<=', $now);
    }

    /**
     * @param  Builder<WebhookDelivery>  $deliveriesQuery
     * @return Builder<WebhookDelivery>
     */
    private static function withoutLease(Builder $deliveriesQuery, CarbonImmutable $now): Builder
    {
        return $deliveriesQuery->where(function (Builder $leaseQuery) use ($now): void {
            $leaseQuery->whereNull('claimed_until')->orWhere('claimed_until', '<=', $now);
        });
    }

    /**
     * @param  Builder<WebhookDelivery>  $deliveriesQuery
     * @return Builder<WebhookDelivery>
     */
    private static function withActiveLease(Builder $deliveriesQuery, CarbonImmutable $now): Builder
    {
        return $deliveriesQuery->where('status', WebhookDeliveryStatusEnum::Pending->value)
            ->where('claimed_until', '>', $now);
    }

    /**
     * Deliveries whose endpoint still belongs to the organisation saved on the
     * delivery at dispatch (both null for an instance endpoint). An endpoint
     * moved to another organisation must never receive, signed with its new
     * secrets, a body that belongs to the old one; the snapshot stays as it is.
     *
     * @param  Builder<WebhookDelivery>  $deliveriesQuery
     * @return Builder<WebhookDelivery>
     */
    private static function withEndpointInItsOrganisation(Builder $deliveriesQuery): Builder
    {
        return $deliveriesQuery->whereHas('endpoint', static function (Builder $endpointQuery): void {
            $endpointQuery->where(static function (Builder $organisationQuery): void {
                $organisationQuery->whereColumn('webhook_endpoints.organisation_id', 'webhook_deliveries.organisation_id')
                    ->orWhere(static fn (Builder $instanceQuery): Builder => $instanceQuery
                        ->whereNull('webhook_endpoints.organisation_id')
                        ->whereNull('webhook_deliveries.organisation_id'));
            });
        });
    }

    /**
     * Pending deliveries no worker holds, whose body has not expired: an
     * expired body is never sent, even before prune clears it.
     *
     * @param  Builder<WebhookDelivery>  $deliveriesQuery
     * @return Builder<WebhookDelivery>
     */
    private function claimable(Builder $deliveriesQuery, CarbonImmutable $now): Builder
    {
        return self::withEndpointInItsOrganisation($deliveriesQuery)
            ->where('status', WebhookDeliveryStatusEnum::Pending->value)
            ->where('payload_expires_at', '>', $now)
            ->where(fn (Builder $leaseQuery): Builder => self::withoutLease($leaseQuery, $now));
    }

    /**
     * The endpoint's concurrency, halved (at least 1) while an overload
     * answer throttles it, until its next success: an overloaded receiver
     * gets fewer parallel requests.
     */
    private function concurrencyOf(WebhookEndpoint $endpoint, int $defaultMaxConcurrency): int
    {
        $maxConcurrency = max(0, min($endpoint->max_concurrency ?? $defaultMaxConcurrency, $this->maxConcurrency));

        return $maxConcurrency === 0 || $endpoint->throttled_at === null
            ? $maxConcurrency
            : max(1, intdiv($maxConcurrency, 2));
    }

    /**
     * The attempts the endpoint may still start in its current one-minute
     * window; null without a limit (`rate_limit_per_minute` null or 0).
     */
    private static function attemptsLeftInWindow(WebhookEndpoint $endpoint, CarbonImmutable $now): ?int
    {
        $limit = $endpoint->rate_limit_per_minute;

        if (! ($limit > 0)) {
            return null;
        }

        return max(0, $limit - (self::isNewWindow($endpoint, $now) ? 0 : $endpoint->rate_window_attempts));
    }

    /**
     * A window begins with the first attempt and lasts a minute.
     */
    private static function isNewWindow(WebhookEndpoint $endpoint, CarbonImmutable $now): bool
    {
        return $endpoint->rate_window_started_at === null || $endpoint->rate_window_started_at->lessThanOrEqualTo($now->subMinute());
    }

    /**
     * Read under the endpoint lock before saving the new attempt. The attempt
     * id reflects recording order even when parallel sends finish out of order.
     */
    private function hasPreviousTimeout(int $endpointId): bool
    {
        return WebhookDeliveryAttempt::onWriteConnection()
            ->whereHas('delivery', static fn (Builder $deliveriesQuery): Builder => $deliveriesQuery->where('endpoint_id', $endpointId))
            ->where('status', '!=', WebhookAttemptStatusEnum::Refused->value)
            ->orderByDesc('id')
            ->value('error_code') === OutboundTransportErrorKindEnum::Timeout->value;
    }

    /**
     * The streak the auto-disable policy reads: a success clears it, a
     * failure extends it and keeps the time it started. Overload also
     * throttles the endpoint, until a success lifts it. The slow standing
     * goes in the same UPDATE.
     *
     * @param  array<string, mixed>  $standingChanges
     */
    private function moveFailureStreak(int $endpointId, bool $isSuccess, bool $isOverloaded, array $standingChanges): void
    {
        $now = CarbonImmutable::now('UTC');
        $endpointQuery = WebhookEndpoint::withTrashed()->whereKey($endpointId);

        if ($isSuccess) {
            $endpointQuery->update(['consecutive_failures' => 0, 'failing_since' => null, 'last_success_at' => $now, 'throttled_at' => null, ...$standingChanges]);

            return;
        }

        $endpointQuery->clone()->increment('consecutive_failures', 1, [
            'last_failure_at' => $now,
            ...($isOverloaded ? ['throttled_at' => $now] : []),
            ...$standingChanges,
        ]);
        $endpointQuery->whereNull('failing_since')->update(['failing_since' => $now]);
    }
}
