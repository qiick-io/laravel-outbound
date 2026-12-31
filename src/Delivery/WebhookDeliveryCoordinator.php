<?php

declare(strict_types=1);

namespace Qiick\Outbound\Delivery;

use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Events\Dispatcher as EventDispatcher;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Qiick\Outbound\Contracts\UserPublicIdResolverContract;
use Qiick\Outbound\Contracts\WebhookSecretResolverContract;
use Qiick\Outbound\Data\DeliveryOutcomeData;
use Qiick\Outbound\Enums\OutboundTransportErrorKindEnum;
use Qiick\Outbound\Enums\WebhookAttemptStatusEnum;
use Qiick\Outbound\Enums\WebhookAttemptTriggerEnum;
use Qiick\Outbound\Enums\WebhookDeliveryStatusEnum;
use Qiick\Outbound\Enums\WebhookEndpointDisabledReasonEnum;
use Qiick\Outbound\Enums\WebhookExhaustedReasonEnum;
use Qiick\Outbound\Enums\WebhookRetryPresetEnum;
use Qiick\Outbound\Enums\WebhookSignatureSchemeEnum;
use Qiick\Outbound\Events\WebhookDeliveredEvent;
use Qiick\Outbound\Events\WebhookDeliveryFailedEvent;
use Qiick\Outbound\Events\WebhookEndpointDisabledEvent;
use Qiick\Outbound\Events\WebhookRedeliveryRequestedEvent;
use Qiick\Outbound\Http\HttpRequestOptions;
use Qiick\Outbound\Http\OutboundHttpException;
use Qiick\Outbound\Http\OutboundHttpLimits;
use Qiick\Outbound\Http\OutboundRequest;
use Qiick\Outbound\Http\PinnedHttpClient;
use Qiick\Outbound\Models\WebhookDelivery;
use Qiick\Outbound\Models\WebhookEndpoint;
use Qiick\Outbound\Retry\RetryAfter;
use Qiick\Outbound\Retry\RetryPolicy;
use Qiick\Outbound\Ssrf\UnsafeUrlException;
use Qiick\Outbound\Ssrf\UrlGuardOptions;
use Qiick\Outbound\Webhooks\SignedWebhook;
use Qiick\Outbound\Webhooks\StandardWebhookSigner;
use Qiick\Outbound\Webhooks\WebhookException;
use Qiick\Outbound\Webhooks\WebhookMessage;
use Qiick\Outbound\Webhooks\WebhookSigningSet;
use SplMinHeap;
use Throwable;

/**
 * Fans an event out to the subscribed endpoints and sends the due attempts.
 *
 * {@see dispatch()} stores one delivery per endpoint with the exact body every
 * attempt signs. {@see work()} (the `outbound:work-deliveries` command, run by
 * the scheduler) leases due deliveries, signs each attempt with the
 * endpoint's signing set and a fresh `webhook-timestamp`, and POSTs it through
 * the package's {@see PinnedHttpClient} only: SSRF guard, pinned address, no
 * proxy, no redirect. Retries are driven by `next_attempt_at`, not by queue
 * delays, so a retry 24 h away survives queue loss.
 *
 * Every non-2xx answer, timeout and connection error is a failure retried on
 * the schedule ({@see RetryPolicy}); a refusal by the guard or the signer is
 * recorded as `refused` and retried the same way, since a DNS answer or a
 * missing secret can change. Each attempt moves the endpoint's failure streak.
 *
 * @api
 */
final class WebhookDeliveryCoordinator
{
    /** Extra lease time over the send deadline for the database write. */
    private const CLAIM_GRACE_SECONDS = 60;

    private const NANOSECONDS_PER_SECOND = 1_000_000_000;

    private const NANOSECONDS_PER_MILLISECOND = 1_000_000;

    private const GONE_HTTP_STATUS = 410;

    /** In a shared run, a single send may use at most a sixth of the run budget. */
    private const SHARED_SEND_BUDGET_DIVISOR = 6;

    private const FAST_LANE = 'fast';

    private const SLOW_LANE = 'slow';

    /**
     * @param  int  $timeoutSeconds  `outbound.webhooks.timeout_seconds` (15)
     * @param  int  $connectTimeoutSeconds  `outbound.http.connect_timeout_seconds`
     * @param  int|null  $maxResponseBytes  `outbound.http.max_response_bytes`
     * @param  UserPublicIdResolverContract  $userPublicIdResolver  resolves the asking user's public id
     * @param  (Closure(): int)|null  $nanosecondClock  monotonic clock for `duration_ms`
     *
     * @internal Resolve the coordinator from the container: the constructor
     *           takes internal collaborators and may change in any release.
     */
    public function __construct(
        private readonly DatabaseDeliveryStore $store,
        private readonly WebhookSecretResolverContract $secretResolver,
        private readonly StandardWebhookSigner $signer,
        private readonly PinnedHttpClient $client,
        private readonly RetryPolicy $retryPolicy,
        private readonly OutboundHttpLimits $limits,
        private readonly int $timeoutSeconds,
        private readonly int $connectTimeoutSeconds,
        private readonly WebhookRetryPresetEnum $defaultRetryPreset,
        private readonly int $defaultMaxConcurrency,
        private readonly ?int $maxResponseBytes,
        private readonly ExceptionHandler $exceptionHandler,
        private readonly EndpointDisablePolicy $disablePolicy,
        private readonly EventDispatcher $events,
        private readonly UserPublicIdResolverContract $userPublicIdResolver,
        private readonly ?Closure $nanosecondClock = null,
    ) {}

    /**
     * Store one pending delivery, due now, for every active endpoint in the
     * scope subscribed to the message type (or to every type). Dispatching
     * the same message again creates nothing: `webhook-id` is unique per
     * endpoint.
     *
     * @param  string|null  $scope  the value the product's scope column stores
     *                              (the integer key of an integer column);
     *                              null for instance-level endpoints
     * @param  string|null  $subjectPublicId  the public id of the person the
     *                                        event is about, if any: the
     *                                        eraser cancels their pending
     *                                        deliveries; it is never sent
     * @param  string|null  $organisationId  the organisation the event belongs to:
     *                                       only its endpoints receive it, and
     *                                       null reaches only instance-level
     *                                       endpoints
     * @return Collection<int, WebhookDelivery> the deliveries created
     *
     * @throws InvalidArgumentException when a scope is given without a scope
     *                                  column or is not an integer for a
     *                                  numeric one, or the subject or the
     *                                  organisation is not a UUID
     * @throws WebhookException when the message cannot be encoded or exceeds the payload limit
     * @throws WebhookDeliveryStorageException when a row cannot be written
     */
    public function dispatch(WebhookMessage $message, ?string $scope = null, ?string $subjectPublicId = null, ?string $organisationId = null): Collection
    {
        if ($subjectPublicId !== null && ! Str::isUuid($subjectPublicId)) {
            throw new InvalidArgumentException('The subject public id must be a UUID.');
        }

        if ($organisationId !== null && ! Str::isUuid($organisationId)) {
            throw new InvalidArgumentException('The organisation id must be a UUID.');
        }

        $body = $message->toPayloadJson();
        $this->signer->assertPayloadSize($body);
        $createdDeliveries = new Collection;

        foreach ($this->store->subscribedEndpoints($message->type, $scope, $organisationId === null ? null : strtolower($organisationId)) as $endpoint) {
            $retryDelays = $this->retryDelaysFor($endpoint);
            $maxAttempts = $this->store->boundMaxAttempts($endpoint->max_attempts ?? count($retryDelays) + 1);
            $delivery = $this->store->createDelivery($endpoint, $message, $body, $maxAttempts, $this->retryPolicy->longestPlanSeconds($retryDelays, $maxAttempts), $subjectPublicId === null ? null : strtolower($subjectPublicId));

            if ($delivery !== null) {
                $createdDeliveries->push($delivery);
            }
        }

        return $createdDeliveries;
    }

    /**
     * Send one attempt for each of up to `$limit` due deliveries, and, with
     * `$maxSeconds`, start none once that long has passed since the run
     * began. Each turn goes to the unit (the organisation, else the scope
     * value, else the creator, else the one unit of endpoints with none of
     * them) that has used the least worker time over about the last ten
     * minutes, added up across runs and workers, with ties going to the
     * oldest due delivery. Candidates come in batches of one per free slot;
     * the next batch is taken once a unit with less time used has run out.
     *
     * A timed-out endpoint is paused (30 s, doubling to 32 min) and gets no
     * further turn until then. Endpoints with a recent slow attempt, or no
     * success yet, are in the slow lane: while other work is due, a slow-lane
     * send goes only once healthy work has gone first for four times as long
     * as the previous slow-lane send took, across workers. With
     * `$shouldSkipSlow` the worker never sends to the slow lane, so a second
     * worker run that way keeps healthy endpoints clear of slow sends.
     *
     * When several units share a run with `$maxSeconds`, each send may use a
     * sixth of it (at most the webhook timeout, at least the connect
     * timeout), and no send starts with less than that left, so the run never
     * overruns. A run of one unit lets its
     * last send finish, so it can overrun the budget by one send.
     *
     * Each delivery is leased on its own, right before its send, for the
     * longest a send can take (the redirect-chain deadline) plus a minute: a
     * run that overlaps this one can never take a delivery this one is still
     * going to send. One delivery's failure is recorded or reported and the
     * batch carries on.
     *
     * Side effects: outbound HTTP POSTs; attempt rows; delivery and endpoint
     * updates; {@see WebhookDeliveredEvent} for a delivered webhook and
     * {@see WebhookDeliveryFailedEvent} for a delivery an attempt left
     * exhausted; unexpected errors reported to the exception handler.
     *
     * @return int the attempts sent or refused
     *
     * @throws InvalidArgumentException when `$limit` or `$maxSeconds` is below 1
     */
    public function work(int $limit, ?int $maxSeconds = null, bool $shouldSkipSlow = false): int
    {
        if ($limit < 1) {
            throw new InvalidArgumentException('The work limit must be at least 1.');
        }

        if ($maxSeconds !== null && $maxSeconds < 1) {
            throw new InvalidArgumentException('The work time budget must be at least 1 second.');
        }

        $attemptCount = 0;
        $deadline = $maxSeconds === null ? PHP_INT_MAX : $this->nanoseconds() + $maxSeconds * self::NANOSECONDS_PER_SECOND;
        $attemptedDeliveries = [];
        $sendBudget = null;
        $seenUnits = [];
        $slowLaneOpensAt = PHP_INT_MIN;
        // The wall clock the slow lane's shared time is compared with,
        // advanced by each send's monotonic time and caught up at each refill.
        $nowMilliseconds = PHP_INT_MIN;

        // A batch holds at most one turn per free slot, so it is refilled
        // until the budget, the limit or the due work runs out. A paused
        // endpoint is not among the candidates; its unit's others go on.
        do {
            $attemptsBefore = $attemptCount;
            $candidatesByLane = [self::FAST_LANE => [], self::SLOW_LANE => []];

            foreach ($this->store->dueCandidates($limit, $this->defaultMaxConcurrency, $shouldSkipSlow) as $candidate) {
                if (! isset($attemptedDeliveries[$candidate->deliveryId])) {
                    $candidatesByLane[$candidate->isSlow ? self::SLOW_LANE : self::FAST_LANE][$candidate->fairnessKey][] = $candidate;
                }
            }

            $units = array_keys($candidatesByLane[self::FAST_LANE] + $candidatesByLane[self::SLOW_LANE]);

            // Each unit starts from the worker time it used lately, in this
            // run, earlier ones and other workers, so a unit whose sends
            // were slow waits behind the others.
            $unitTime = array_map(static fn (int $milliseconds): int => $milliseconds * self::NANOSECONDS_PER_MILLISECOND, $this->store->workerTimeOf($units, CarbonImmutable::now('UTC')));
            $slowLaneOpensAt = max($slowLaneOpensAt, $this->store->slowLaneOpensAt()?->getTimestampMs() ?? PHP_INT_MIN);
            $nowMilliseconds = max($nowMilliseconds, CarbonImmutable::now('UTC')->getTimestampMs());

            // A run is shared once it has seen two units, in one batch or across batches.
            $seenUnits += array_flip($units);

            if ($maxSeconds !== null && count($seenUnits) > 1) {
                $sendBudget ??= $this->sharedSendBudget($maxSeconds);
            }

            // Sorting one head per unit and lane keeps all its other
            // deliveries in due order while its position changes after each
            // attempt.
            /** @var array<string, SplMinHeap<array{int, int, int, string, int}>> $turns */
            $turns = [self::FAST_LANE => new SplMinHeap, self::SLOW_LANE => new SplMinHeap];

            foreach ($candidatesByLane as $lane => $candidatesByUnit) {
                foreach ($candidatesByUnit as $unit => $candidates) {
                    $turns[$lane]->insert([$unitTime[$unit], $candidates[0]->nextAttemptAt, $candidates[0]->deliveryId, $unit, 0]);
                }
            }

            // The least time of a unit that used up its candidates in this
            // batch: a unit with more time used waits for the refill, so the
            // batch size does not hand the rest of the run to slow units.
            $exhaustedUnitTime = PHP_INT_MAX;

            while (($lane = self::nextLane($turns, $candidatesByLane[self::FAST_LANE] !== [], $exhaustedUnitTime, $slowLaneOpensAt, $nowMilliseconds)) !== null) {
                [, , , $unit, $position] = $turns[$lane]->extract();
                $candidate = $candidatesByLane[$lane][$unit][$position];
                $attemptedDeliveries[$candidate->deliveryId] = $candidate->deliveryId;
                $startedAt = $this->nanoseconds();
                $hasTimedOut = false;

                // A send cut short by the run's end would be recorded as the
                // receiver's timeout: in a shared run, start none without its
                // full share.
                if ($deadline - $startedAt < ($sendBudget ?? 1)) {
                    return $attemptCount;
                }

                try {
                    $delivery = $this->store->claim($candidate->deliveryId, $this->limits->totalDeadlineSeconds + self::CLAIM_GRACE_SECONDS, $this->defaultMaxConcurrency);

                    if ($delivery !== null) {
                        $attemptCount++;
                        $hasTimedOut = $this->attempt($delivery, $sendBudget === null ? null : $startedAt + $sendBudget);
                    }
                } catch (Throwable $exception) {
                    // A failed claim leaves the delivery due. A failed write after
                    // transport leaves it due after the lease expires.
                    $this->exceptionHandler->report($exception);
                }

                $sendNanoseconds = $this->nanoseconds() - $startedAt;
                $sendMilliseconds = intdiv($sendNanoseconds, self::NANOSECONDS_PER_MILLISECOND);
                $unitTime[$unit] += $sendNanoseconds;
                $nowMilliseconds += $sendMilliseconds;
                // A failed write ends the run with the exception: the attempt
                // is already recorded, and the next scheduled run goes on.
                $this->store->recordWorkerTime($unit, $sendMilliseconds, CarbonImmutable::now('UTC'));

                if ($lane === self::SLOW_LANE) {
                    $slowLaneOpensAt = max($slowLaneOpensAt, $nowMilliseconds + (self::slowLaneDivisor() - 1) * $sendMilliseconds);
                    $this->store->closeSlowLaneUntil(CarbonImmutable::createFromTimestampMsUTC($slowLaneOpensAt));
                }

                if ($attemptCount === $limit) {
                    return $attemptCount;
                }

                // A batch without healthy work ends after a slow send, so the
                // refill sees healthy work that became due meanwhile.
                if ($lane === self::SLOW_LANE && $candidatesByLane[self::FAST_LANE] === [] && $sendMilliseconds >= DatabaseDeliveryStore::slowSendMilliseconds()) {
                    break;
                }

                // The unit's other endpoints come back with the next batch.
                if ($hasTimedOut) {
                    continue;
                }

                $nextPosition = $position + 1;
                $next = $candidatesByLane[$lane][$unit][$nextPosition] ?? null;

                if ($next === null) {
                    $exhaustedUnitTime = min($exhaustedUnitTime, $unitTime[$unit]);
                } else {
                    $turns[$lane]->insert([$unitTime[$unit], $next->nextAttemptAt, $next->deliveryId, $unit, $nextPosition]);
                }
            }
            // Nothing could be claimed: the rest belongs to another worker.
        } while ($attemptCount > $attemptsBefore);

        return $attemptCount;
    }

    /**
     * The lane of the next turn, or null when the batch has none left. The
     * slow lane runs freely when the batch holds no healthy work (the batch
     * then ends after each slow send, see {@see work()}). Otherwise
     * its turn goes only once the lane is open, and before a healthy turn
     * only when its unit has used less time (or is due earlier); a batch
     * whose healthy turns ran out ends, so the refill brings more of them.
     *
     * @param  array<string, SplMinHeap<array{int, int, int, string, int}>>  $turns
     */
    private static function nextLane(array $turns, bool $hasFastWork, int $exhaustedUnitTime, int $slowLaneOpensAt, int $nowMilliseconds): ?string
    {
        $hasFastTurn = ! $turns[self::FAST_LANE]->isEmpty() && $turns[self::FAST_LANE]->top()[0] <= $exhaustedUnitTime;
        $hasSlowTurn = ! $turns[self::SLOW_LANE]->isEmpty() && $turns[self::SLOW_LANE]->top()[0] <= $exhaustedUnitTime;

        if ($hasSlowTurn && (! $hasFastWork || ($nowMilliseconds >= $slowLaneOpensAt && (! $hasFastTurn || $turns[self::SLOW_LANE]->top() < $turns[self::FAST_LANE]->top())))) {
            return self::SLOW_LANE;
        }

        return $hasFastTurn ? self::FAST_LANE : null;
    }

    /**
     * After a slow-lane send, healthy work goes first for four times as long:
     * it keeps four fifths. A method rather than a constant: a constant's
     * lines have no coverage.
     */
    private static function slowLaneDivisor(): int
    {
        return 5;
    }

    /**
     * A sixth of the run budget, at most the webhook timeout, and at least
     * the connect timeout (within the budget), so a short budget still lets
     * a receiver answer.
     */
    private function sharedSendBudget(int $maxSeconds): int
    {
        $budget = $maxSeconds * self::NANOSECONDS_PER_SECOND;

        return min(
            max(intdiv($budget, self::SHARED_SEND_BUDGET_DIVISOR), $this->connectTimeoutSeconds * self::NANOSECONDS_PER_SECOND),
            $this->timeoutSeconds * self::NANOSECONDS_PER_SECOND,
            $budget,
        );
    }

    /** @return bool whether this endpoint timed out and should yield its remaining turns */
    private function attempt(WebhookDelivery $delivery, ?int $sendDeadline): bool
    {
        $endpoint = $delivery->endpoint;
        $attemptNumber = $delivery->attempts_count + 1;
        $attemptedAt = CarbonImmutable::now('UTC');
        $startedAt = $this->nanoseconds();

        try {
            $outcome = $this->send($delivery, $endpoint, $attemptedAt->getTimestamp(), $sendDeadline);

            // Nothing went out, and nothing is recorded: a cancelled delivery
            // is never claimed again, and prune exhausts an expired one.
            if ($outcome === null) {
                return false;
            }
        } catch (Throwable $exception) {
            // An endpoint row the request cannot be built from (a non-string
            // header, a value encrypted under a lost APP_KEY): the attempt
            // still counts, so the delivery moves towards exhausted, and the
            // operator hears of it. The package's messages carry no value.
            $this->exceptionHandler->report($exception);
            $outcome = $this->outcome(WebhookAttemptStatusEnum::Refused, 'internal_error', 'The attempt could not be prepared.');
        }

        $durationMilliseconds = intdiv($this->nanoseconds() - $startedAt, self::NANOSECONDS_PER_MILLISECOND);

        $httpStatus = $outcome->response?->status();
        $isSuccess = $outcome->status === WebhookAttemptStatusEnum::Delivered;
        // A refusal (signing, guard, internal error) is the package's, not the receiver's.
        $isReceiverOutcome = $outcome->status !== WebhookAttemptStatusEnum::Refused;

        $isRecorded = $this->recordAttempt($delivery, $endpoint, $outcome, $attemptNumber, $attemptedAt, $durationMilliseconds);

        if ($isRecorded && $isSuccess) {
            $this->events->dispatch(new WebhookDeliveredEvent($delivery->public_id, $delivery->event_id, $endpoint->public_id, $attemptNumber, $attemptedAt));
        }

        // A redelivery asked during the send keeps the delivery pending, so
        // the stored status decides.
        if ($isRecorded && $delivery->refresh()->status === WebhookDeliveryStatusEnum::Exhausted) {
            $this->events->dispatch(new WebhookDeliveryFailedEvent(
                $delivery->public_id,
                $endpoint->public_id,
                $delivery->event_type,
                // An exhausted delivery always has its reason; the fallback only types it.
                $delivery->exhausted_reason ?? WebhookExhaustedReasonEnum::MaxAttempts,
                $delivery->attempts_count,
                $attemptedAt,
            ));
        }

        // An attempt another worker already recorded, or a refusal on the
        // package's side, decides nothing.
        if ($isRecorded && $isReceiverOutcome && ! $isSuccess) {
            $endpoint->refresh();

            try {
                $disableSettings = $this->disablePolicy->settingsFor($endpoint);
            } catch (Throwable $settingsException) {
                // A failed settings read must not leave a gone endpoint active.
                $this->exceptionHandler->report($settingsException);
                $disableSettings = new WebhookEndpointDisableSettingsData;
            }

            $disableReason = $this->disablePolicy->reasonToDisable($endpoint, $httpStatus, $attemptedAt, $disableSettings);

            if ($disableReason !== null) {
                $this->disable($endpoint, $disableReason, $attemptedAt, $this->disablePolicy->streakStillRequired($disableReason, $attemptedAt, $disableSettings));
            }
        }

        return $outcome->errorCode === OutboundTransportErrorKindEnum::Timeout->value;
    }

    /**
     * Persist one attempt and its delivery changes. A response whose text the
     * database refuses (binary, invalid UTF-8) is retried without the derived
     * header and request-id fields: the outcome still counts, so a delivered
     * webhook is never sent again and a failing one keeps moving towards
     * exhausted.
     */
    private function recordAttempt(
        WebhookDelivery $delivery,
        WebhookEndpoint $endpoint,
        DeliveryOutcomeData $outcome,
        int $attemptNumber,
        CarbonImmutable $attemptedAt,
        int $durationMilliseconds,
    ): bool {
        $response = $outcome->response;
        $httpStatus = $response?->status();
        $responseReceivedAt = CarbonImmutable::now('UTC');
        // A missing header reads as '', which parses to null.
        $retryAfterSeconds = $response === null ? null : RetryAfter::parseForDelivery($this->firstHeaderValue($response, 'Retry-After'), $responseReceivedAt);
        $hasPreparationTimedOut = $outcome->status === WebhookAttemptStatusEnum::Refused && $outcome->errorCode === 'dns';
        // Receiver-directed waits start with the response. A DNS refusal
        // starts its wait once preparation ends, so slow lookups back off.
        // Round up because the database stores whole seconds.
        $retryFrom = $hasPreparationTimedOut || ($retryAfterSeconds > 0 && RetryPolicy::isOverloadStatus($httpStatus))
            ? $responseReceivedAt->ceilSecond()
            : $attemptedAt;
        $isSuccess = $outcome->status === WebhookAttemptStatusEnum::Delivered;
        $statusChanges = $isSuccess
            ? ['status' => WebhookDeliveryStatusEnum::Delivered, 'delivered_at' => $attemptedAt, 'next_attempt_at' => null]
            : $this->scheduleAfterFailure($delivery, $endpoint, $attemptNumber, $httpStatus, $retryAfterSeconds, $retryFrom);

        $errorMessage = DeliveryAttempt::sanitizeErrorMessage($outcome->errorMessage);

        $attemptAttributes = [
            // A redelivery request's trigger; otherwise `schedule`. The store
            // records its user from the claim (`claimed_triggered_by`).
            'trigger' => $delivery->next_attempt_trigger ?? WebhookAttemptTriggerEnum::Schedule,
            'attempt' => $attemptNumber,
            'status' => $outcome->status,
            'webhook_timestamp' => $attemptedAt->getTimestamp(),
            'signature_schemes' => WebhookSignatureSchemeEnum::V1->value,
            'secret_public_ids' => $outcome->secretPublicIds,
            'http_status' => $httpStatus,
            'error_code' => $outcome->errorCode,
            'error_message' => $errorMessage,
            'retry_after_seconds' => $retryAfterSeconds,
            'response_headers' => $response === null ? null : $this->keptResponseHeaders($response),
            'response_bytes' => $response === null ? null : strlen($response->body()),
            'duration_ms' => $durationMilliseconds,
            'receiver_request_id' => $response === null ? null : $this->receiverRequestIdOf($response),
            'attempted_at' => $attemptedAt,
            'next_attempt_at' => $statusChanges['next_attempt_at'],
        ];
        $deliveryChanges = [
            ...$statusChanges,
            'last_attempt_at' => $attemptedAt,
            'last_http_status' => $httpStatus,
            'last_error' => $errorMessage,
            'next_attempt_trigger' => null,
            'next_attempt_triggered_by' => null,
        ];

        $isReceiverOutcome = $outcome->status !== WebhookAttemptStatusEnum::Refused;

        try {
            return $this->store->recordAttempt($delivery, $attemptAttributes, $deliveryChanges, $isSuccess, $isReceiverOutcome, $hasPreparationTimedOut);
        } catch (Throwable) {
            return $this->store->recordAttempt($delivery, [...$attemptAttributes, 'response_headers' => null, 'receiver_request_id' => null], $deliveryChanges, $isSuccess, $isReceiverOutcome, $hasPreparationTimedOut);
        }
    }

    /**
     * Send one delivery again, with the same `webhook-id` (its event id), a
     * fresh `webhook-timestamp` and fresh signatures: Standard Webhooks
     * "Webhook metadata" keeps the id across retries, so a consumer that
     * already processed it deduplicates it. The worker
     * sends it on its next run. A settled delivery gets exactly one more
     * attempt; a pending one keeps its schedule.
     *
     * Side effect: fires {@see WebhookRedeliveryRequestedEvent}.
     *
     * @param  int|null  $triggeredBy  the user who asked, recorded on the attempt;
     *                                 only their public id reaches the event
     * @return bool false when the delivery no longer exists
     *
     * @throws WebhookException when the endpoint is disabled or deleted, has
     *                          moved to another organisation, or the body has
     *                          been pruned
     */
    public function redeliver(WebhookDelivery $delivery, ?int $triggeredBy = null): bool
    {
        // A delivery taken from a listing may come without its endpoint, and
        // strict Eloquent models refuse to load it lazily.
        $delivery->loadMissing('endpoint');
        $this->assertCanRedeliverTo($delivery->endpoint);

        if ($delivery->status === WebhookDeliveryStatusEnum::Cancelled) {
            throw new WebhookException('A cancelled delivery was withdrawn and cannot be redelivered.');
        }

        if ($delivery->organisation_id !== $delivery->endpoint->organisation_id) {
            throw new WebhookException('The endpoint has moved to another organisation since this delivery; it cannot be redelivered.');
        }

        if ($delivery->payload === null || $delivery->payload_expires_at->lessThanOrEqualTo(CarbonImmutable::now())) {
            throw new WebhookException('Webhook delivery body has been pruned or has expired; it cannot be redelivered.');
        }

        // Checked again in the update itself: a prune or a cancel may have
        // run since the caller loaded the delivery.
        $scheduledCount = $this->store->scheduleRedelivery(
            WebhookDelivery::query()
                ->whereKey($delivery->id)
                ->tap($this->withLiveBody(...))
                ->where('status', '!=', WebhookDeliveryStatusEnum::Cancelled),
            WebhookAttemptTriggerEnum::Manual,
            $triggeredBy,
        );

        if ($scheduledCount === 0) {
            return false;
        }

        // The owner may have fixed their receiver: try it on the next run, in the slow lane.
        $this->store->endPause($delivery->endpoint_id);

        $this->events->dispatch(new WebhookRedeliveryRequestedEvent(
            $delivery->endpoint->public_id,
            $scheduledCount,
            WebhookAttemptTriggerEnum::Manual,
            triggeredBy: $this->triggeredByPublicId($triggeredBy),
            deliveryPublicId: $delivery->public_id,
        ));

        return true;
    }

    /**
     * Send again every delivery of the endpoint created in [`$from`,
     * `$until`) whose status is one of `$statuses` ("Redeliver failed
     * since…"), as {@see redeliver()} does one. Deliveries whose body has been
     * pruned, or that were dispatched while the endpoint belonged to another
     * organisation, are skipped. The worker's fairness keeps a large range from
     * starving other endpoints.
     *
     * Side effect: fires {@see WebhookRedeliveryRequestedEvent} when any
     * delivery was scheduled.
     *
     * @param  list<WebhookDeliveryStatusEnum>  $statuses
     * @param  int|null  $triggeredBy  the user who asked, recorded on the attempts;
     *                                 only their public id reaches the event
     * @return int the deliveries scheduled
     *
     * @throws WebhookException when the endpoint is disabled or deleted, the
     *                          range is empty, or no status is given
     */
    public function redeliverRange(WebhookEndpoint $endpoint, CarbonImmutable $from, CarbonImmutable $until, array $statuses, ?int $triggeredBy = null): int
    {
        $this->assertCanRedeliverTo($endpoint);

        if ($until <= $from) {
            throw new WebhookException('The redelivery range must end after it starts.');
        }

        if ($statuses === []) {
            throw new WebhookException('A bulk redelivery needs at least one status.');
        }

        if (in_array(WebhookDeliveryStatusEnum::Cancelled, $statuses, true)) {
            throw new WebhookException('A cancelled delivery was withdrawn and cannot be redelivered.');
        }

        $scheduledCount = $this->store->scheduleRedelivery(
            WebhookDelivery::query()
                ->where('endpoint_id', $endpoint->id)
                ->where('created_at', '>=', $from->utc())
                ->where('created_at', '<', $until->utc())
                // Laravel binds backed enums by their value.
                ->whereIn('status', $statuses)
                ->tap($this->withLiveBody(...)),
            WebhookAttemptTriggerEnum::Bulk,
            $triggeredBy,
        );

        if ($scheduledCount > 0) {
            $this->events->dispatch(new WebhookRedeliveryRequestedEvent(
                $endpoint->public_id,
                $scheduledCount,
                WebhookAttemptTriggerEnum::Bulk,
                triggeredBy: $this->triggeredByPublicId($triggeredBy),
                from: $from,
                until: $until,
                statuses: $statuses,
            ));
        }

        return $scheduledCount;
    }

    /**
     * The public id an audit listener may keep. The database records the
     * numeric user key on the attempts, but no internal id may leave this
     * package in an event. The product's resolver knows where its users keep
     * their public id; the coordinator checks the shape before publishing it.
     */
    private function triggeredByPublicId(?int $triggeredBy): ?string
    {
        if ($triggeredBy === null) {
            return null;
        }

        $publicId = $this->userPublicIdResolver->publicId($triggeredBy);

        return is_string($publicId) && Str::isUuid($publicId) ? strtolower($publicId) : null;
    }

    /**
     * Deliveries whose body is still there and not yet expired: a body past
     * its retention may only wait for the next prune.
     *
     * @param  Builder<WebhookDelivery>  $deliveriesQuery
     */
    private function withLiveBody(Builder $deliveriesQuery): void
    {
        $deliveriesQuery->whereNotNull('payload')->where('payload_expires_at', '>', CarbonImmutable::now('UTC'));
    }

    /**
     * @throws WebhookException when the endpoint is disabled or deleted: its
     *                          deliveries would wait unseen
     */
    private function assertCanRedeliverTo(WebhookEndpoint $endpoint): void
    {
        if (! $endpoint->is_active || $endpoint->trashed()) {
            throw new WebhookException('Webhook endpoint is disabled; enable it before redelivering.');
        }
    }

    /**
     * Stop deliveries to an endpoint by hand (`disabled_reason = manual`).
     * Its pending deliveries wait; new events are not stored for it.
     *
     * Side effect: fires {@see WebhookEndpointDisabledEvent} once.
     *
     * @return bool false when the endpoint was already disabled
     */
    public function disableEndpoint(WebhookEndpoint $endpoint): bool
    {
        return $this->disable($endpoint, WebhookEndpointDisabledReasonEnum::Manual, CarbonImmutable::now('UTC'));
    }

    /**
     * Resume deliveries to a disabled endpoint, with a clean failure streak,
     * so the next failure does not disable it again at once. Its pending
     * deliveries resume on their schedule.
     *
     * @return bool false when the endpoint was already active
     */
    public function enableEndpoint(WebhookEndpoint $endpoint): bool
    {
        return $this->store->enableEndpoint($endpoint->id);
    }

    /**
     * Delete an endpoint for good, soft-deleted or not, with its deliveries,
     * attempts, secrets and subscriptions. Call it before you delete the
     * organisation or project the endpoint belongs to. It cannot be undone,
     * and pending deliveries are never sent; `$endpoint->delete()` keeps the
     * history instead.
     *
     * @return bool false when the endpoint no longer exists
     */
    public function purgeEndpoint(WebhookEndpoint $endpoint): bool
    {
        return $this->store->purgeEndpoint($endpoint->id);
    }

    /**
     * @param  array{minConsecutiveFailures: int, failingSinceAtLatest: CarbonImmutable|null}|null  $streakStillRequired
     */
    private function disable(WebhookEndpoint $endpoint, WebhookEndpointDisabledReasonEnum $reason, CarbonImmutable $disabledAt, ?array $streakStillRequired = null): bool
    {
        if (! $this->store->disableEndpoint($endpoint->id, $reason, $disabledAt, $streakStillRequired)) {
            return false;
        }

        $this->events->dispatch(new WebhookEndpointDisabledEvent($endpoint->public_id, $reason, $disabledAt));

        return true;
    }

    /**
     * Null when nothing was sent: the delivery was cancelled, or its body
     * expired, since the claim.
     */
    private function send(WebhookDelivery $delivery, WebhookEndpoint $endpoint, int $webhookTimestamp, ?int $sendDeadline): ?DeliveryOutcomeData
    {
        // A beta row can still expect a different wire format. Read the stored
        // value directly because current schemas have no such attribute.
        if ($endpoint->getRawOriginal('legacy_profile') !== null) {
            return $this->outcome(WebhookAttemptStatusEnum::Refused, 'legacy_profile', 'Webhook endpoint still names a removed legacy profile.');
        }

        try {
            $signingSet = $this->secretResolver->signingSetFor($endpoint);
            $signedWebhook = $this->sign($delivery, $signingSet, $webhookTimestamp);
        } catch (WebhookException $exception) {
            return $this->outcome(WebhookAttemptStatusEnum::Refused, 'signing', $exception->getMessage());
        }

        // Recorded from here on: after a transport error the receiver may have the body.
        $secretPublicIds = $signingSet->secretPublicIds();

        try {
            $response = $this->client->send(
                'POST',
                $endpoint->url,
                function (OutboundRequest $request) use ($endpoint, $signedWebhook): void {
                    $request->withHeaders($this->staticHeadersOf($endpoint))
                        ->withHeaders($signedWebhook->headers)
                        ->withBody($signedWebhook->rawBody, 'application/json');
                },
                $this->requestOptionsFor($endpoint, $sendDeadline),
                // The eraser may have cancelled the delivery, or its body may
                // have expired, since this worker claimed it: read the row
                // again after DNS, right before the transport. Known limit: a
                // cancel committed after this read, while the request is
                // being written, is not stopped; it cannot be recalled.
                function () use ($delivery): void {
                    if (! $this->store->isSendable($delivery)) {
                        throw new DeliveryNotSendableException($this->store->hasOwnedExpiredClaim($delivery));
                    }
                },
            );
        } catch (DeliveryNotSendableException $exception) {
            return $exception->hasOwnedLeaseExpired
                ? $this->outcome(WebhookAttemptStatusEnum::Refused, 'dns', 'Webhook lease expired during address resolution.')
                : null;
        } catch (UnsafeUrlException $exception) {
            return $this->outcome(WebhookAttemptStatusEnum::Refused, 'ssrf_refused', $exception->getMessage(), null, $secretPublicIds);
        } catch (InvalidArgumentException $exception) {
            return $this->outcome(WebhookAttemptStatusEnum::Refused, 'request_refused', $exception->getMessage(), null, $secretPublicIds);
        } catch (OutboundHttpException $exception) {
            // timeout, tls, dns or connection; "transport" for a refusal of the
            // client's own without a kind (a response over max_response_bytes).
            $errorCode = $exception->transportErrorKind()->value ?? 'transport';

            return $this->outcome(WebhookAttemptStatusEnum::Failed, $errorCode, $exception->getMessage(), null, $secretPublicIds);
        }

        if ($response->successful()) {
            return $this->outcome(WebhookAttemptStatusEnum::Delivered, null, null, $response, $secretPublicIds);
        }

        // Standard Webhooks "Delivery success and failure": 410 asks the sender to stop.
        $errorCode = $response->status() === self::GONE_HTTP_STATUS ? 'gone' : 'http_status';

        return $this->outcome(WebhookAttemptStatusEnum::Failed, $errorCode, 'HTTP '.$response->status(), $response, $secretPublicIds);
    }

    /**
     * @throws WebhookException when the body is gone, is not the one stored at
     *                          dispatch, or the signer refuses
     */
    private function sign(WebhookDelivery $delivery, WebhookSigningSet $signingSet, int $webhookTimestamp): SignedWebhook
    {
        $rawBody = $delivery->payload;

        if ($rawBody === null) {
            throw new WebhookException('Webhook delivery body has been pruned.');
        }

        if (! $delivery->payloadMatches($rawBody)) {
            throw new WebhookException('Webhook delivery body does not match its stored digest.');
        }

        return $this->signer->sign($delivery->event_id, $webhookTimestamp, $rawBody, $signingSet->secrets());
    }

    /**
     * @param  list<string>|null  $secretPublicIds
     */
    private function outcome(
        WebhookAttemptStatusEnum $status,
        ?string $errorCode,
        ?string $errorMessage,
        ?Response $response = null,
        ?array $secretPublicIds = null,
    ): DeliveryOutcomeData {
        return new DeliveryOutcomeData($status, $errorCode, $errorMessage, $response, $secretPublicIds);
    }

    /**
     * A retried delivery stays `pending`; only its next attempt moves.
     *
     * @return array{status?: WebhookDeliveryStatusEnum, exhausted_reason?: WebhookExhaustedReasonEnum|null, next_attempt_at: CarbonImmutable|null}
     */
    private function scheduleAfterFailure(
        WebhookDelivery $delivery,
        WebhookEndpoint $endpoint,
        int $attemptNumber,
        ?int $httpStatus,
        ?int $retryAfterSeconds,
        CarbonImmutable $retryFrom,
    ): array {
        $decision = $this->retryPolicy->decide($attemptNumber, $delivery->max_attempts, $this->retryDelaysFor($endpoint), $httpStatus, $retryAfterSeconds);

        if ($decision->delaySeconds === null) {
            return ['status' => WebhookDeliveryStatusEnum::Exhausted, 'exhausted_reason' => $decision->exhaustedReason, 'next_attempt_at' => null];
        }

        return ['next_attempt_at' => $retryFrom->addSeconds($decision->delaySeconds)];
    }

    /**
     * The endpoint's preset, or the configured one when it names none (or
     * one the package does not know).
     *
     * @return list<int>
     */
    private function retryDelaysFor(WebhookEndpoint $endpoint): array
    {
        return (WebhookRetryPresetEnum::tryFrom((string) $endpoint->retry_preset) ?? $this->defaultRetryPreset)->delays();
    }

    private function requestOptionsFor(WebhookEndpoint $endpoint, ?int $sendDeadline): HttpRequestOptions
    {
        // A row written before the model refused it, or around the model, can
        // hold a timeout below 1 second: it falls back like null.
        $endpointTimeoutSeconds = $endpoint->timeout_seconds;
        $timeoutSeconds = min(
            $endpointTimeoutSeconds < 1 ? $this->timeoutSeconds : $endpointTimeoutSeconds,
            $this->timeoutSeconds,
            $this->limits->maxTimeoutSeconds,
        );
        $remainingSeconds = $sendDeadline === null ? $timeoutSeconds : max(0, ($sendDeadline - $this->nanoseconds()) / self::NANOSECONDS_PER_SECOND);

        return new HttpRequestOptions(
            timeoutSeconds: $timeoutSeconds,
            connectTimeoutSeconds: $this->connectTimeoutSeconds,
            maxResponseBytes: $this->maxResponseBytes,
            urlOptions: new UrlGuardOptions(
                // Only tightens: the guard ORs it with its own setting.
                httpsOnly: $endpoint->https_only ?? false,
                // Private hosts only for an endpoint set to, under the
                // ssrf.allow_private_hosts ceiling; anything else is false.
                allowPrivateHosts: $endpoint->allow_private_hosts === true,
            ),
            totalDeadlineSeconds: min($timeoutSeconds, $remainingSeconds),
        );
    }

    /**
     * The endpoint's static headers, minus those the package sets: they
     * cannot replace the signature, its inputs or the content type. A value
     * that is not a string makes the request unbuildable (an internal error).
     *
     * @return array<string, string>
     */
    private function staticHeadersOf(WebhookEndpoint $endpoint): array
    {
        return array_filter(
            $endpoint->headers ?? [],
            static fn (string $headerName): bool => ! in_array(
                strtolower($headerName),
                [
                    'webhook-id', 'webhook-timestamp', 'webhook-signature', 'content-type',
                    // Framing and hop-by-hop headers belong to the transport.
                    'content-length', 'transfer-encoding', 'connection', 'expect', 'te', 'upgrade', 'proxy-authorization',
                ],
                true,
            ),
            ARRAY_FILTER_USE_KEY,
        );
    }

    /**
     * Response headers kept on an attempt, from a fixed allowlist rather than
     * a hash, which could not be read back: useful for debugging, never a
     * credential. Anything else, `Set-Cookie` included, is
     * dropped, and each value is cut at 255 characters.
     *
     * @return array<string, string>
     */
    private function keptResponseHeaders(Response $response): array
    {
        $keptHeaders = [];

        foreach (['content-type', 'retry-after', 'x-request-id', 'date'] as $headerName) {
            // Valid UTF-8 without control or format characters, cut by
            // characters: the database refuses anything else, and products
            // show these values.
            // @phpstan-ignore argument.type (a fixed pattern on scrubbed UTF-8: preg_replace cannot fail)
            $headerValue = mb_substr(preg_replace('/[\p{Cc}\p{Cf}]/u', '', mb_scrub($this->firstHeaderValue($response, $headerName), 'UTF-8')), 0, 255);

            if ($headerValue !== '') {
                $keptHeaders[$headerName] = $headerValue;
            }
        }

        return $keptHeaders;
    }

    /**
     * The receiver's `X-Request-Id`, reduced to a token (letters, digits and
     * `._:-`) for a `string(128)` column. An id that does not fit is stored as
     * null, never cut: a truncated id could join an attempt to a different
     * receiver request.
     */
    private function receiverRequestIdOf(Response $response): ?string
    {
        $receiverRequestId = (string) preg_replace('/[^A-Za-z0-9._:-]/', '', $this->firstHeaderValue($response, 'X-Request-Id'));

        if ($receiverRequestId === '' || strlen($receiverRequestId) > 128) {
            return null;
        }

        return $receiverRequestId;
    }

    /**
     * The first value of a header: a repeated header is joined with commas
     * otherwise, which no parser here accepts.
     */
    private function firstHeaderValue(Response $response, string $headerName): string
    {
        return $response->toPsrResponse()->getHeader($headerName)[0] ?? '';
    }

    private function nanoseconds(): int
    {
        return $this->nanosecondClock === null ? hrtime(true) : ($this->nanosecondClock)();
    }
}
