<?php

declare(strict_types=1);

namespace Qiick\Outbound\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use PDOException;
use Qiick\Outbound\Crypto\VersionedEncryptedCast;
use Qiick\Outbound\Delivery\WebhookDeliveryConcurrencyException;
use Qiick\Outbound\Delivery\WebhookDeliveryStorageException;
use Qiick\Outbound\Enums\WebhookAttemptTriggerEnum;
use Qiick\Outbound\Enums\WebhookDeliveryStatusEnum;
use Qiick\Outbound\Enums\WebhookDeliveryTriggerEnum;
use Qiick\Outbound\Enums\WebhookExhaustedReasonEnum;
use Qiick\Outbound\Models\Concerns\PackageModelTrait;
use UnexpectedValueException;

/**
 * One event for one endpoint (`webhook_deliveries`), with its retry state.
 *
 * `payload` is the exact raw body that every attempt signs, encrypted at rest
 * and hidden from arrays and JSON, like its hash: bodies can carry personal
 * data, and a raw body never goes into logs or event payloads. The body,
 * its hash and its length are set together, only
 * through {@see usePayload()}; the retry state is the package's to write.
 *
 * `payload_hash` is the unkeyed digest of the body, tagged with its algorithm
 * (`sha256:<hex>`; a bare 64-hex value from before the tag is a legacy
 * SHA-256), used to
 * deduplicate and to verify a body after it is pruned; the eraser clears it
 * on a delivery about the person, since it derives from their data. A short body can be
 * guessed from it, so it is hidden from arrays, and a failed {@see save()}
 * is rethrown without its bindings. Writes through the query builder
 * (`insert()`, `update()`, `upsert()`) are not wrapped, and query recorders
 * (Telescope, Debugbar, Flare's query bindings, `DB::listen`) see the hash of
 * every successful write.
 *
 * @property int $id
 * @property string $public_id
 * @property int $endpoint_id
 * @property string $event_id
 * @property string $event_type
 * @property CarbonImmutable $occurred_at
 * @property string $payload_version
 * @property WebhookDeliveryStatusEnum $status
 * @property int $attempts_count
 * @property int $max_attempts
 * @property CarbonImmutable|null $next_attempt_at
 * @property CarbonImmutable|null $claimed_until
 * @property int|null $claimed_triggered_by
 * @property WebhookExhaustedReasonEnum|null $exhausted_reason
 * @property WebhookAttemptTriggerEnum|null $next_attempt_trigger
 * @property int|null $next_attempt_triggered_by
 * @property int $redelivery_requests
 * @property CarbonImmutable|null $last_attempt_at
 * @property CarbonImmutable|null $delivered_at
 * @property int|null $last_http_status
 * @property string|null $last_error
 * @property string|null $payload
 * @property string|null $payload_hash
 * @property int $payload_bytes
 * @property CarbonImmutable $payload_expires_at
 * @property WebhookDeliveryTriggerEnum $trigger
 * @property string|null $subject_public_id
 * @property string|null $organisation_id the endpoint's organisation at dispatch, kept if the endpoint moves
 * @property array<string, mixed>|null $metadata
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read WebhookEndpoint $endpoint
 *
 * @api
 */
class WebhookDelivery extends Model
{
    use PackageModelTrait;

    /** The digest new rows are written with; {@see payloadMatches()} also reads older ones. */
    public const string PAYLOAD_HASH_ALGORITHM = 'sha256';

    protected $table = 'webhook_deliveries';

    /**
     * @return BelongsTo<WebhookEndpoint, $this>
     */
    public function endpoint(): BelongsTo
    {
        return $this->belongsTo(WebhookEndpoint::class, 'endpoint_id')->withTrashed();
    }

    /**
     * @return HasMany<WebhookDeliveryAttempt, $this>
     */
    public function attempts(): HasMany
    {
        return $this->hasMany(WebhookDeliveryAttempt::class, 'delivery_id');
    }

    /**
     * A failed write is rethrown without its bindings, so `payload_hash`
     * never reaches an exception message or a log. The write runs in its own
     * transaction, a savepoint inside the caller's: on PostgreSQL a refused
     * duplicate would otherwise abort the product's whole transaction.
     *
     * @param  array{touch?: bool|null}  $options
     *
     * @throws WebhookDeliveryStorageException when the row cannot be written
     * @throws WebhookDeliveryConcurrencyException on a deadlock or serialization
     *                                             failure, which a product
     *                                             transaction may retry
     */
    public function save(array $options = []): bool
    {
        try {
            /** @var bool $isSaved Laravel 12 types transaction() as mixed. */
            $isSaved = $this->getConnection()->transaction(fn (): bool => parent::save($options));

            return $isSaved;
        } catch (PDOException $databaseException) {
            // QueryException and, inside a transaction, DeadlockException.
            throw WebhookDeliveryStorageException::withoutBindings($databaseException);
        }
    }

    /**
     * Store the exact raw body with its tagged digest (`sha256:<hex>`) and its
     * length in bytes, so the three always agree. Does not save.
     */
    public function usePayload(#[\SensitiveParameter] string $rawBody): static
    {
        $this->setAttribute('payload', $rawBody);

        return $this->forceFill([
            'payload_hash' => self::PAYLOAD_HASH_ALGORITHM.':'.hash(self::PAYLOAD_HASH_ALGORITHM, $rawBody),
            'payload_bytes' => strlen($rawBody),
        ]);
    }

    /**
     * Whether the stored digest is the digest of this body, under the algorithm
     * the row names, so a body is still verifiable after a digest change.
     *
     * @throws UnexpectedValueException when the stored digest names an unknown
     *                                  algorithm: fail closed, never a guess
     */
    public function payloadMatches(#[\SensitiveParameter] string $rawBody): bool
    {
        if ($this->payload_hash === null) {
            return false;
        }

        // A bare 64-hex value is the legacy untagged SHA-256.
        $taggedDigest = str_contains($this->payload_hash, ':') ? $this->payload_hash : 'sha256:'.$this->payload_hash;
        $sha256Prefix = self::PAYLOAD_HASH_ALGORITHM.':';

        if (! str_starts_with($taggedDigest, $sha256Prefix)) {
            throw new UnexpectedValueException('Unknown payload digest algorithm.');
        }

        return hash_equals(substr($taggedDigest, strlen($sha256Prefix)), hash(self::PAYLOAD_HASH_ALGORITHM, $rawBody));
    }

    /**
     * @return list<string>
     */
    protected function fillableAttributes(): array
    {
        return ['event_id', 'event_type', 'occurred_at', 'payload_version', 'max_attempts', 'trigger', 'metadata'];
    }

    /**
     * @return list<string>
     */
    protected function privateAttributes(): array
    {
        return ['endpoint_id', ...$this->diagnosticSensitiveAttributes(), 'next_attempt_triggered_by', 'claimed_triggered_by', 'subject_public_id'];
    }

    /** @return list<string> */
    protected function diagnosticSensitiveAttributes(): array
    {
        return ['payload', 'payload_hash'];
    }

    /**
     * @return array<string, bool|int|string>
     */
    protected function databaseDefaults(): array
    {
        return [
            'status' => 'pending',
            'attempts_count' => 0,
            'redelivery_requests' => 0,
            'trigger' => 'event',
        ];
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'occurred_at' => 'immutable_datetime',
            'status' => WebhookDeliveryStatusEnum::class,
            'next_attempt_at' => 'immutable_datetime',
            'claimed_until' => 'immutable_datetime',
            'exhausted_reason' => WebhookExhaustedReasonEnum::class,
            'next_attempt_trigger' => WebhookAttemptTriggerEnum::class,
            'last_attempt_at' => 'immutable_datetime',
            'delivered_at' => 'immutable_datetime',
            'payload' => VersionedEncryptedCast::class,
            'payload_expires_at' => 'immutable_datetime',
            'trigger' => WebhookDeliveryTriggerEnum::class,
            'metadata' => 'array',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
