<?php

declare(strict_types=1);

namespace Qiick\Outbound\Erasure;

use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Str;
use InvalidArgumentException;
use PDOException;
use Qiick\Outbound\Data\CollectionPageSizeData;
use Qiick\Outbound\Delivery\WebhookDeliveryConcurrencyException;
use Qiick\Outbound\Delivery\WebhookDeliveryStorageException;
use Qiick\Outbound\Enums\WebhookDeliveryStatusEnum;
use Qiick\Outbound\Events\SubjectErasedEvent;
use Qiick\Outbound\Models\WebhookDelivery;
use RuntimeException;
use SensitiveParameter;

/**
 * GDPR erasure of one person's data held by outbound (qiick fleet erasure
 * standard, `.qiick/standards/erasure.md`).
 *
 * Endpoints and the delivery log are the organisation's, so both modes
 * anonymise and nothing is deleted:
 *
 * - the person is unlinked from the endpoints they created
 *   (`created_by`), the redeliveries they asked for
 *   (`next_attempt_triggered_by`, and `claimed_triggered_by` while one is
 *   on the wire) and the attempts those sent
 *   (`triggered_by`);
 * - a delivery the product queued about them (`subject_public_id`, set at
 *   dispatch) loses its payload, its hash, metadata and the reference, and a pending one is
 *   cancelled, so it is never sent; the coordinator never records an attempt
 *   over a cancelled delivery, even one a worker claimed before the cancel.
 *
 * With an organisation, only that organisation's rows change: its endpoints
 * (`organisation_id`), the deliveries whose organisation snapshot is it, and
 * those deliveries' attempts; the person's data elsewhere stays.
 *
 * A delivery queued without a subject cannot be attributed: its payload stays
 * encrypted for the payload retention only (30 days at most, whatever its
 * retry plan) and is then pruned. Endpoint configuration (`name`, `url`, `headers`) is the
 * organisation's, not the person's.
 *
 * Matching id sets are fixed by an ordered id ceiling at the first read of
 * each set, then walked in keyset pages. One package transaction is kept:
 * the fleet eraser shape requires it, lock order matches the worker, and
 * paging only bounds memory and bind sets inside that transaction. Rows
 * committed after a set's ceiling are left for a later run, matching the
 * previous single pluck of that set.
 *
 * @api
 *
 * @phpstan-import-type StoreCounts from ErasureReport
 */
final readonly class OutboundEraser
{
    public const string DELETE = 'delete';

    public const string ANONYMISE = 'anonymise';

    public function __construct(
        private Dispatcher $events,
        private CollectionPageSizeData $collectionPageSize = new CollectionPageSizeData,
    ) {}

    /**
     * Side effects: one transaction on the package's connection (a savepoint
     * inside the caller's); after the outermost commit, one
     * {@see SubjectErasedEvent}. A dry run writes and dispatches nothing.
     *
     * @param  list<string>  $publicIds  the person's principal and API key public ids
     * @param  list<string>  $identifiers  unused: outbound keeps no free text about the person
     *
     * @throws InvalidArgumentException on an unknown mode, a public id or an
     *                                  organisation that is not a UUID, or a
     *                                  blank identifier
     * @throws RuntimeException when the database refuses a statement
     */
    public function erase(
        #[SensitiveParameter] string $userId,
        #[SensitiveParameter] string $userPublicId,
        string $mode,
        #[SensitiveParameter] array $publicIds = [],
        #[SensitiveParameter] array $identifiers = [],
        ?string $organisationId = null,
        bool $dryRun = false,
    ): ErasureReport {
        $this->validate($userPublicId, $mode, $publicIds, $identifiers);

        if ($organisationId !== null && ! Str::isUuid($organisationId)) {
            throw new InvalidArgumentException('Outbound erasure organisation must be a UUID.');
        }

        $organisationId = $organisationId === null ? null : strtolower($organisationId);

        // The user columns are bigint foreign keys: a textual key matches no
        // row, and comparing it would let MySQL coerce it to another user's id.
        $userKey = ctype_digit($userId) && (string) (int) $userId === $userId ? (int) $userId : null;
        // Dispatch stores the subject in lower case: compare the same spelling.
        $subjectPublicIds = array_map(strtolower(...), [$userPublicId, ...$publicIds]);
        $connection = (new WebhookDelivery)->getConnection();

        try {
            /** @var ErasureReport $report Laravel 12 types transaction() as mixed. */
            $report = $connection->transaction(function () use ($connection, $mode, $dryRun, $userKey, $subjectPublicIds, $organisationId): ErasureReport {
                // Match the worker's lock order. Lock endpoints before
                // deliveries and acquire every delivery write lock before
                // erasing attempts, including the deliveries the person
                // asked to redeliver.
                $endpointCount = $this->unlinkEndpoints($connection, $userKey, $organisationId, $dryRun);
                $subjectDeliveryCeiling = $this->matchingIdCeiling($this->deliveriesAboutThePerson($connection, $subjectPublicIds, $organisationId), 'webhook_deliveries.id');
                $askedDeliveryCeiling = $userKey === null ? null : $this->matchingIdCeiling($this->deliveriesAskedBy($connection, $userKey, $organisationId), 'webhook_deliveries.id');
                $deliveryCount = $this->countDeliveries($connection, $userKey, $subjectPublicIds, $organisationId, $subjectDeliveryCeiling, $askedDeliveryCeiling);
                // Lock matching deliveries before attempts, then erase attempts
                // while subject_public_id still identifies them. Scrubbing first
                // would make a live subquery miss those deliveries.
                $this->lockDeliveries($connection, $userKey, $subjectPublicIds, $organisationId, $subjectDeliveryCeiling, $askedDeliveryCeiling);
                $attemptCount = $this->eraseAttempts($connection, $userKey, $subjectPublicIds, $organisationId, $dryRun, $subjectDeliveryCeiling);
                $this->eraseDeliveries($connection, $userKey, $subjectPublicIds, $organisationId, $dryRun, $subjectDeliveryCeiling, $askedDeliveryCeiling);
                $report = new ErasureReport('qiick/laravel-outbound', $mode, $dryRun, [
                    'webhook_endpoints' => $this->anonymised($endpointCount),
                    'webhook_deliveries' => $this->anonymised($deliveryCount),
                    'webhook_delivery_attempts' => $this->anonymised($attemptCount),
                ]);

                // Registered inside this transaction, so it waits for this
                // connection's commit and no other connection's.
                if (! $dryRun) {
                    $connection->afterCommit(fn () => $this->events->dispatch(new SubjectErasedEvent($report)));
                }

                return $report;
            });
        } catch (PDOException $databaseException) {
            // A QueryException or DeadlockException message interpolates its
            // bindings: the person's ids. A deadlock stays one, so the
            // product's transaction can retry.
            $sanitisedException = WebhookDeliveryStorageException::withoutBindings($databaseException);

            throw $sanitisedException instanceof WebhookDeliveryConcurrencyException
                ? $sanitisedException
                : new RuntimeException('Outbound erasure database operation failed.');
        }

        return $report;
    }

    /**
     * @return int the endpoints the person created, now unlinked
     */
    private function unlinkEndpoints(ConnectionInterface $connection, ?int $userKey, ?string $organisationId, bool $isDryRun): int
    {
        if ($userKey === null) {
            return 0;
        }

        $endpointQuery = $connection->table('webhook_endpoints')->where('webhook_endpoints.created_by', $userKey)
            ->when($organisationId !== null, fn (Builder $query): Builder => $query->where('webhook_endpoints.organisation_id', $organisationId));
        $unlinkedCount = 0;
        $now = CarbonImmutable::now('UTC');

        $this->eachLockedIdPage($endpointQuery, 'webhook_endpoints.id', $this->matchingIdCeiling($endpointQuery, 'webhook_endpoints.id'), function (array $endpointIds) use ($connection, $isDryRun, $now, &$unlinkedCount): void {
            $unlinkedCount += count($endpointIds);

            if (! $isDryRun) {
                $connection->table('webhook_endpoints')->whereIn('webhook_endpoints.id', $endpointIds)->update(['created_by' => null, 'updated_at' => $now]);
            }
        });

        return $unlinkedCount;
    }

    /**
     * @param  list<string>  $subjectPublicIds
     * @return int the deliveries about the person or redelivered at their request, each counted once
     */
    private function countDeliveries(ConnectionInterface $connection, ?int $userKey, array $subjectPublicIds, ?string $organisationId, mixed $subjectDeliveryCeiling, mixed $askedDeliveryCeiling): int
    {
        $changedCount = $this->countMatching($this->deliveriesAboutThePerson($connection, $subjectPublicIds, $organisationId), 'webhook_deliveries.id', $subjectDeliveryCeiling);

        if ($userKey === null) {
            return $changedCount;
        }

        $askedOnlyQuery = $this->deliveriesAskedBy($connection, $userKey, $organisationId)
            ->where(function (Builder $notSubjectQuery) use ($subjectPublicIds): void {
                $notSubjectQuery->whereNull('webhook_deliveries.subject_public_id')
                    ->orWhereNotIn('webhook_deliveries.subject_public_id', $subjectPublicIds);
            });

        return $changedCount + $this->countMatching($askedOnlyQuery, 'webhook_deliveries.id', $askedDeliveryCeiling);
    }

    /**
     * @param  list<string>  $subjectPublicIds
     */
    private function lockDeliveries(ConnectionInterface $connection, ?int $userKey, array $subjectPublicIds, ?string $organisationId, mixed $subjectDeliveryCeiling, mixed $askedDeliveryCeiling): void
    {
        $this->eachLockedIdPage($this->deliveriesAboutThePerson($connection, $subjectPublicIds, $organisationId), 'webhook_deliveries.id', $subjectDeliveryCeiling, static function (): void {});

        if ($userKey === null) {
            return;
        }

        $this->eachLockedIdPage($this->deliveriesAskedBy($connection, $userKey, $organisationId), 'webhook_deliveries.id', $askedDeliveryCeiling, static function (): void {});
    }

    /**
     * @param  list<string>  $subjectPublicIds
     */
    private function eraseDeliveries(ConnectionInterface $connection, ?int $userKey, array $subjectPublicIds, ?string $organisationId, bool $isDryRun, mixed $subjectDeliveryCeiling, mixed $askedDeliveryCeiling): void
    {
        if ($isDryRun) {
            return;
        }

        $now = CarbonImmutable::now('UTC');

        $this->eachLockedIdPage($this->deliveriesAboutThePerson($connection, $subjectPublicIds, $organisationId), 'webhook_deliveries.id', $subjectDeliveryCeiling, function (array $deliveryIds) use ($connection, $now): void {
            $connection->table('webhook_deliveries')->whereIn('webhook_deliveries.id', $deliveryIds)->where('webhook_deliveries.status', WebhookDeliveryStatusEnum::Pending->value)->update([
                'status' => WebhookDeliveryStatusEnum::Cancelled->value,
                'next_attempt_at' => null,
            ]);
            $connection->table('webhook_deliveries')->whereIn('webhook_deliveries.id', $deliveryIds)
                ->update(['payload' => null, 'payload_hash' => null, 'subject_public_id' => null, 'metadata' => null, 'updated_at' => $now]);
        });

        if ($userKey === null) {
            return;
        }

        $this->eachLockedIdPage($this->deliveriesAskedBy($connection, $userKey, $organisationId), 'webhook_deliveries.id', $askedDeliveryCeiling, function (array $askedForIds) use ($connection, $userKey, $now): void {
            $connection->table('webhook_deliveries')->whereIn('webhook_deliveries.id', $askedForIds)->where('webhook_deliveries.next_attempt_triggered_by', $userKey)
                ->update(['next_attempt_triggered_by' => null, 'updated_at' => $now]);
            // An attempt on the wire for them records no asker.
            $connection->table('webhook_deliveries')->whereIn('webhook_deliveries.id', $askedForIds)->where('webhook_deliveries.claimed_triggered_by', $userKey)
                ->update(['claimed_triggered_by' => null, 'updated_at' => $now]);
        });
    }

    /**
     * The attempts the person triggered lose the link; every attempt of a
     * delivery about them, whoever triggered it, loses metadata and what
     * the receiver answered (`response_headers`, `receiver_request_id`): a
     * receiver may echo a customer reference in `X-Request-Id`.
     *
     * @param  list<string>  $subjectPublicIds
     * @return int the attempts changed, each counted once
     */
    private function eraseAttempts(ConnectionInterface $connection, ?int $userKey, array $subjectPublicIds, ?string $organisationId, bool $isDryRun, mixed $subjectDeliveryCeiling): int
    {
        $count = 0;
        $overlap = 0;
        $subjectDeliveryIds = $this->deliveriesAboutThePerson($connection, $subjectPublicIds, $organisationId)
            ->when($subjectDeliveryCeiling !== null, fn (Builder $query): Builder => $query->where('webhook_deliveries.id', '<=', $subjectDeliveryCeiling))
            ->select('webhook_deliveries.id');
        $subjectAttempts = $connection->table('webhook_delivery_attempts')
            ->whereIn('webhook_delivery_attempts.delivery_id', $subjectDeliveryIds);
        $subjectAttemptCeiling = $this->matchingIdCeiling($subjectAttempts, 'webhook_delivery_attempts.id');

        if ($subjectAttemptCeiling !== null) {
            $subjectAttempts->where('webhook_delivery_attempts.id', '<=', $subjectAttemptCeiling)
                ->select('webhook_delivery_attempts.id', 'webhook_delivery_attempts.triggered_by')
                ->lockForUpdate()
                ->chunkById($this->collectionPageSize->rows, function ($attempts) use ($connection, $userKey, $isDryRun, &$count, &$overlap): void {
                    $count += $attempts->count();

                    if ($isDryRun) {
                        if ($userKey !== null) {
                            $overlap += $attempts->whereNotNull('triggered_by')->where('triggered_by', $userKey)->count();
                        }

                        return;
                    }

                    $batch = $connection->table('webhook_delivery_attempts')->whereIn('webhook_delivery_attempts.id', $attempts->pluck('id')->all());
                    $batch->update(['response_headers' => null, 'receiver_request_id' => null, 'metadata' => null]);

                    if ($userKey !== null) {
                        $batch->where('webhook_delivery_attempts.triggered_by', $userKey)->update(['triggered_by' => null]);
                    }
                }, 'webhook_delivery_attempts.id', 'id');
        }

        if ($userKey === null) {
            return $count;
        }

        // The live run already unlinked the asker on subject attempts. A dry
        // run sees those links here again and subtracts them from its total.
        $askedAttempts = $connection->table('webhook_delivery_attempts')->where('webhook_delivery_attempts.triggered_by', $userKey)
            ->when($organisationId !== null, fn (Builder $query): Builder => $query->whereIn('webhook_delivery_attempts.delivery_id', fn (Builder $deliveries): Builder => $deliveries
                ->select('webhook_deliveries.id')->from('webhook_deliveries')->where('webhook_deliveries.organisation_id', $organisationId)));
        $askedAttemptCeiling = $this->matchingIdCeiling($askedAttempts, 'webhook_delivery_attempts.id');

        if ($askedAttemptCeiling !== null) {
            $askedAttempts->where('webhook_delivery_attempts.id', '<=', $askedAttemptCeiling)
                ->select('webhook_delivery_attempts.id')->lockForUpdate()->chunkById($this->collectionPageSize->rows, function ($attempts) use ($connection, $isDryRun, &$count): void {
                    $count += $attempts->count();

                    if (! $isDryRun) {
                        $connection->table('webhook_delivery_attempts')->whereIn('webhook_delivery_attempts.id', $attempts->pluck('id')->all())->update(['triggered_by' => null]);
                    }
                }, 'webhook_delivery_attempts.id', 'id');
        }

        return $count - $overlap;
    }

    /**
     * @param  list<string>  $subjectPublicIds
     */
    private function deliveriesAboutThePerson(ConnectionInterface $connection, array $subjectPublicIds, ?string $organisationId): Builder
    {
        return $connection->table('webhook_deliveries')
            ->whereIn('webhook_deliveries.subject_public_id', $subjectPublicIds)
            ->when($organisationId !== null, fn (Builder $query): Builder => $query->where('webhook_deliveries.organisation_id', $organisationId));
    }

    private function deliveriesAskedBy(ConnectionInterface $connection, int $userKey, ?string $organisationId): Builder
    {
        return $connection->table('webhook_deliveries')
            ->where(fn (Builder $askedQuery) => $askedQuery->where('webhook_deliveries.next_attempt_triggered_by', $userKey)->orWhere('webhook_deliveries.claimed_triggered_by', $userKey))
            ->when($organisationId !== null, fn (Builder $query): Builder => $query->where('webhook_deliveries.organisation_id', $organisationId));
    }

    /**
     * Walk a matching id set in keyset pages after fixing its ceiling, so a
     * later page cannot pick up a row committed after the first read.
     *
     * After a live write the filter columns change, so each page re-reads
     * remaining matches with id greater than the last processed id.
     *
     * @param  Closure(list<mixed>): void  $consumePage
     */
    private function eachLockedIdPage(Builder $matchingQuery, string $qualifiedKey, mixed $matchingIdCeiling, Closure $consumePage): void
    {
        if ($matchingIdCeiling === null) {
            return;
        }

        $afterId = 0;

        while (true) {
            $pageIds = array_values($matchingQuery->clone()
                ->where($qualifiedKey, '<=', $matchingIdCeiling)
                ->where($qualifiedKey, '>', $afterId)
                ->orderBy($qualifiedKey)
                ->limit($this->collectionPageSize->rows)
                ->lockForUpdate()
                ->pluck($qualifiedKey)
                ->all());

            if ($pageIds === []) {
                return;
            }

            $consumePage($pageIds);
            $afterId = $pageIds[array_key_last($pageIds)];

            if (count($pageIds) < $this->collectionPageSize->rows) {
                return;
            }
        }
    }

    private function countMatching(Builder $matchingQuery, string $qualifiedKey, mixed $matchingIdCeiling): int
    {
        if ($matchingIdCeiling === null) {
            return 0;
        }

        return $matchingQuery->clone()->where($qualifiedKey, '<=', $matchingIdCeiling)->count();
    }

    private function matchingIdCeiling(Builder $matchingQuery, string $qualifiedKey): mixed
    {
        return $matchingQuery->clone()->max($qualifiedKey);
    }

    /**
     * @param  array<mixed>  $publicIds
     * @param  array<mixed>  $identifiers
     *
     * @throws InvalidArgumentException
     */
    private function validate(string $userPublicId, string $mode, array $publicIds, array $identifiers): void
    {
        if (! in_array($mode, [self::DELETE, self::ANONYMISE], true)) {
            throw new InvalidArgumentException('Unknown outbound erasure mode.');
        }

        foreach ([$userPublicId, ...$publicIds] as $publicId) {
            if (! is_string($publicId) || ! Str::isUuid($publicId)) {
                throw new InvalidArgumentException('Outbound erasure public ids must be UUIDs.');
            }
        }

        foreach ($identifiers as $identifier) {
            if (! is_string($identifier) || trim($identifier) === '') {
                throw new InvalidArgumentException('Outbound erasure identifiers must be non-empty strings.');
            }
        }
    }

    /**
     * @return StoreCounts
     */
    private function anonymised(int $rowCount): array
    {
        return ['deleted' => 0, 'anonymised' => $rowCount, 'kept' => 0, 'reason' => null];
    }
}
