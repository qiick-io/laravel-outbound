<?php

declare(strict_types=1);

namespace Qiick\Outbound\Erasure;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Str;
use InvalidArgumentException;
use PDOException;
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
 * @api
 *
 * @phpstan-import-type StoreCounts from ErasureReport
 */
final readonly class OutboundEraser
{
    public const string DELETE = 'delete';

    public const string ANONYMISE = 'anonymise';

    /** Keep every update comfortably below the smallest supported bind limit. */
    private const int BATCH_SIZE = 500;

    public function __construct(private Dispatcher $events) {}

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
                $deliveryIdsAboutThePerson = $connection->table('webhook_deliveries')
                    ->whereIn('subject_public_id', $subjectPublicIds)
                    ->when($organisationId !== null, fn (Builder $query): Builder => $query->where('organisation_id', $organisationId))
                    ->lockForUpdate()
                    ->pluck('id')
                    ->all();
                $deliveryCount = $this->eraseDeliveries($connection, $userKey, $deliveryIdsAboutThePerson, $organisationId, $dryRun);
                $attemptCount = $this->eraseAttempts($connection, $userKey, $deliveryIdsAboutThePerson, $organisationId, $dryRun);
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

        $endpointIds = $connection->table('webhook_endpoints')->where('created_by', $userKey)
            ->when($organisationId !== null, fn (Builder $query): Builder => $query->where('organisation_id', $organisationId))
            ->lockForUpdate()->pluck('id')->all();

        if (! $isDryRun) {
            $now = CarbonImmutable::now('UTC');

            foreach (array_chunk($endpointIds, self::BATCH_SIZE) as $endpointBatch) {
                $connection->table('webhook_endpoints')->whereIn('id', $endpointBatch)->update(['created_by' => null, 'updated_at' => $now]);
            }
        }

        return count($endpointIds);
    }

    /**
     * @param  array<mixed>  $deliveryIdsAboutThePerson  locked by the caller
     * @return int the deliveries about the person or redelivered at their request, each counted once
     */
    private function eraseDeliveries(ConnectionInterface $connection, ?int $userKey, array $deliveryIdsAboutThePerson, ?string $organisationId, bool $isDryRun): int
    {
        $askedForIds = $userKey === null ? [] : $connection->table('webhook_deliveries')
            ->where(fn (Builder $askedQuery) => $askedQuery->where('next_attempt_triggered_by', $userKey)->orWhere('claimed_triggered_by', $userKey))
            ->when($organisationId !== null, fn (Builder $query): Builder => $query->where('organisation_id', $organisationId))
            ->lockForUpdate()
            ->pluck('id')
            ->all();
        $changedCount = collect([...$deliveryIdsAboutThePerson, ...$askedForIds])->unique()->count();

        if ($isDryRun) {
            return $changedCount;
        }

        $now = CarbonImmutable::now('UTC');

        foreach (array_chunk($deliveryIdsAboutThePerson, self::BATCH_SIZE) as $deliveryBatch) {
            $connection->table('webhook_deliveries')->whereIn('id', $deliveryBatch)->where('status', WebhookDeliveryStatusEnum::Pending->value)->update([
                'status' => WebhookDeliveryStatusEnum::Cancelled->value,
                'next_attempt_at' => null,
            ]);
            $connection->table('webhook_deliveries')->whereIn('id', $deliveryBatch)
                ->update(['payload' => null, 'payload_hash' => null, 'subject_public_id' => null, 'metadata' => null, 'updated_at' => $now]);
        }

        foreach (array_chunk($askedForIds, self::BATCH_SIZE) as $askedForBatch) {
            $connection->table('webhook_deliveries')->whereIn('id', $askedForBatch)->where('next_attempt_triggered_by', $userKey)
                ->update(['next_attempt_triggered_by' => null, 'updated_at' => $now]);
            // An attempt on the wire for them records no asker.
            $connection->table('webhook_deliveries')->whereIn('id', $askedForBatch)->where('claimed_triggered_by', $userKey)
                ->update(['claimed_triggered_by' => null, 'updated_at' => $now]);
        }

        return $changedCount;
    }

    /**
     * The attempts the person triggered lose the link; every attempt of a
     * delivery about them, whoever triggered it, loses metadata and what
     * the receiver answered (`response_headers`, `receiver_request_id`): a
     * receiver may echo a customer reference in `X-Request-Id`.
     *
     * @param  array<mixed>  $aboutThePerson  the deliveries about the person, locked by the caller
     * @return int the attempts changed, each counted once
     */
    private function eraseAttempts(ConnectionInterface $connection, ?int $userKey, array $aboutThePerson, ?string $organisationId, bool $isDryRun): int
    {
        $count = 0;
        $overlap = 0;

        foreach (array_chunk($aboutThePerson, self::BATCH_SIZE) as $deliveryBatch) {
            $subjectAttempts = $connection->table('webhook_delivery_attempts')->whereIn('delivery_id', $deliveryBatch);

            $subjectAttempts->select('id', 'triggered_by')->lockForUpdate()->chunkById(self::BATCH_SIZE, function ($attempts) use ($connection, $userKey, $isDryRun, &$count, &$overlap): void {
                $count += $attempts->count();

                if ($isDryRun) {
                    if ($userKey !== null) {
                        $overlap += $attempts->whereNotNull('triggered_by')->where('triggered_by', $userKey)->count();
                    }

                    return;
                }

                $batch = $connection->table('webhook_delivery_attempts')->whereIn('id', $attempts->pluck('id')->all());
                $batch->update(['response_headers' => null, 'receiver_request_id' => null, 'metadata' => null]);

                if ($userKey !== null) {
                    $batch->where('triggered_by', $userKey)->update(['triggered_by' => null]);
                }
            });
        }

        if ($userKey === null) {
            return $count;
        }

        // The live run already unlinked the asker on subject attempts. A dry
        // run sees those links here again and subtracts them from its total.
        $connection->table('webhook_delivery_attempts')->where('triggered_by', $userKey)
            ->when($organisationId !== null, fn (Builder $query): Builder => $query->whereIn('delivery_id', fn (Builder $deliveries): Builder => $deliveries
                ->select('id')->from('webhook_deliveries')->where('organisation_id', $organisationId)))
            ->select('id')->lockForUpdate()->chunkById(self::BATCH_SIZE, function ($attempts) use ($connection, $isDryRun, &$count): void {
                $count += $attempts->count();

                if (! $isDryRun) {
                    $connection->table('webhook_delivery_attempts')->whereIn('id', $attempts->pluck('id')->all())->update(['triggered_by' => null]);
                }
            });

        return $count - $overlap;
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
