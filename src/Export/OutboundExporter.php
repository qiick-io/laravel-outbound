<?php

declare(strict_types=1);

namespace Qiick\Outbound\Export;

use Closure;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Generator;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\LazyCollection;
use Illuminate\Support\Str;
use InvalidArgumentException;
use JsonException;
use PDOException;
use Qiick\Outbound\Crypto\VersionedEncryptedCast;
use Qiick\Outbound\Data\CollectionPageSizeData;
use Qiick\Outbound\Erasure\OutboundEraser;
use Qiick\Outbound\Models\WebhookDelivery;
use RuntimeException;
use SensitiveParameter;
use stdClass;
use Throwable;

/**
 * @api GDPR Art. 15 / 20 export of one person's data held by this package.
 *
 * It mirrors {@see OutboundEraser}: the same arguments,
 * the same numeric user key and lower-cased subject UUIDs, and the same three
 * store names and row selections. Every store is `observed`: endpoint settings
 * belong to the organisation, and deliveries and attempts are records the
 * package made while serving it, not data the person handed to this package.
 *
 * A row about the person as subject is exported in full. A record the person
 * only created or acted on for somebody else is reference-only: `type`,
 * `public_id`, `action` and `at`, so the export proves the person's connection
 * without carrying another person's data. Every store keeps the conservative
 * `observed` basis; the mixed endpoint store marks each row with a scalar
 * `basis` that overrides it. Person-configured endpoint headers and webhook
 * secrets are presence rows with `value: null` and `secret: true`. Internal
 * signing material (`public_key`, `key_ref`) and receiver response headers are
 * omitted entirely, and no secret value is ever exported.
 *
 * Only query builders read the stores, so nothing is written, no model event
 * is dispatched, no cache key is read or cleaned and no log record is made.
 * The raw delivery body is decrypted only for a delivery about the person.
 * Dates are RFC 3339 UTC strings, JSON columns keep their JSON text, and
 * booleans and integers stay scalar.
 *
 * @phpstan-type ExportRow array<string, scalar|null>
 * @phpstan-type ExportStore array{basis: 'provided'|'observed', rows: list<ExportRow>}
 * @phpstan-type ExportRowStream array{basis: 'provided'|'observed', rows: Generator<int, ExportRow>}
 * @phpstan-type EndpointDefinition array{basis: 'provided'|'observed', columns: list<string>}
 * @phpstan-type StoreDefinition array{basis: 'provided'|'observed', columns: list<string>, integers: list<string>, instants: list<string>}
 */
final readonly class OutboundExporter
{
    /** Portable data the person supplied; outbound holds none of its own. */
    public const string PROVIDED = 'provided';

    /** Access-only data the package observed about the person. */
    public const string OBSERVED = 'observed';

    /** Encrypted delivery bodies can be large even before they are decoded. */
    private const int DELIVERY_BATCH_SIZE = 25;

    /**
     * @internal Resolve the exporter from the container: the constructor
     *           takes internal collaborators and may change in any release.
     */
    public function __construct(
        private CollectionPageSizeData $collectionPageSize = new CollectionPageSizeData,
    ) {}

    /**
     * Columns and scalar kinds of the three stores of `ErasureReport`.
     *
     * A method, not a class constant: the schema is part of the read path, so
     * every export exercises the shape it returns.
     *
     * @return array{
     *     webhook_endpoints: EndpointDefinition,
     *     webhook_deliveries: StoreDefinition,
     *     webhook_delivery_attempts: StoreDefinition
     * }
     */
    private function storeDefinitions(): array
    {
        return [
            'webhook_endpoints' => [
                'basis' => self::OBSERVED,
                // The endpoint row is reference-only, but its id joins secrets
                // and its headers and creation time are needed for the export.
                'columns' => ['id', 'public_id', 'created_at', 'headers'],
            ],
            'webhook_deliveries' => [
                'basis' => self::OBSERVED,
                'columns' => [
                    'public_id', 'event_id', 'event_type', 'occurred_at', 'payload_version', 'status',
                    'attempts_count', 'max_attempts', 'next_attempt_at', 'claimed_until', 'exhausted_reason',
                    'next_attempt_trigger', 'redelivery_requests', 'last_attempt_at', 'delivered_at',
                    'last_http_status', 'last_error', 'payload', 'payload_bytes', 'payload_expires_at', 'trigger',
                    'subject_public_id', 'metadata', 'created_at', 'updated_at',
                    // Selected to attribute a reference row or to verify the body, never exported.
                    'next_attempt_triggered_by', 'claimed_triggered_by', 'endpoint_id', 'payload_hash',
                ],
                'integers' => ['attempts_count', 'max_attempts', 'redelivery_requests', 'last_http_status', 'payload_bytes'],
                'instants' => [
                    'occurred_at', 'next_attempt_at', 'claimed_until', 'last_attempt_at', 'delivered_at',
                    'payload_expires_at', 'created_at', 'updated_at',
                ],
            ],
            'webhook_delivery_attempts' => [
                'basis' => self::OBSERVED,
                'columns' => [
                    'public_id', 'attempt', 'trigger', 'status', 'webhook_timestamp', 'signature_schemes',
                    'secret_public_ids', 'http_status', 'error_code', 'error_message',
                    'retry_after_seconds', 'response_bytes', 'duration_ms',
                    // Not receiver_request_id or pinned_address: the receiver's and
                    // the transport's operational data, not the person's.
                    'trace_id', 'attempted_at', 'next_attempt_at', 'metadata', 'created_at',
                    // Selected to attribute a reference row, never exported.
                    'triggered_by',
                ],
                'integers' => ['attempt', 'webhook_timestamp', 'http_status', 'retry_after_seconds', 'response_bytes', 'duration_ms'],
                'instants' => ['attempted_at', 'next_attempt_at', 'created_at'],
            ],
        ];
    }

    /**
     * @param  list<string>  $publicIds  the person's principal and API key public ids, as for the eraser
     * @return array{webhook_endpoints: ExportStore, webhook_deliveries: ExportStore, webhook_delivery_attempts: ExportStore}
     *
     * With an organisation, only that organisation's endpoints, deliveries
     * (by their organisation snapshot) and those deliveries' attempts.
     *
     * The result holds every row in memory. For a person with tens of
     * thousands of deliveries, use {@see stream()}.
     *
     * @throws InvalidArgumentException when a public id or the organisation is not a UUID
     * @throws RuntimeException when a store or a delivery body cannot be read; the message carries no personal value
     */
    public function export(
        #[SensitiveParameter] string $userId,
        #[SensitiveParameter] string $userPublicId,
        #[SensitiveParameter] array $publicIds = [],
        #[SensitiveParameter] ?string $organisationId = null,
    ): array {
        $stores = $this->stream($userId, $userPublicId, $publicIds, $organisationId);

        return [
            'webhook_endpoints' => $this->collect($stores['webhook_endpoints']),
            'webhook_deliveries' => $this->collect($stores['webhook_deliveries']),
            'webhook_delivery_attempts' => $this->collect($stores['webhook_delivery_attempts']),
        ];
    }

    /**
     * The same export with the rows of each store as a generator that reads
     * them in blocks, so the caller can write each row out and memory does not
     * grow with the export. Each generator can be read once.
     *
     * A read that fails throws from the generator, after earlier rows were
     * handed out: discard the partial file.
     *
     * @param  list<string>  $publicIds  the person's principal and API key public ids, as for the eraser
     * @return array{webhook_endpoints: ExportRowStream, webhook_deliveries: ExportRowStream, webhook_delivery_attempts: ExportRowStream}
     *
     * @throws InvalidArgumentException when a public id or the organisation is not a UUID
     * @throws RuntimeException from the generators, when a store or a delivery body cannot be read; the message carries no personal value
     */
    public function stream(
        #[SensitiveParameter] string $userId,
        #[SensitiveParameter] string $userPublicId,
        #[SensitiveParameter] array $publicIds = [],
        #[SensitiveParameter] ?string $organisationId = null,
    ): array {
        $this->validate($userPublicId, $publicIds);

        if ($organisationId !== null && ! Str::isUuid($organisationId)) {
            throw new InvalidArgumentException('Outbound export organisation must be a UUID.');
        }

        $organisationId = $organisationId === null ? null : strtolower($organisationId);

        $userKey = $this->numericUserKey($userId);
        $subjectPublicIds = array_map(strtolower(...), [$userPublicId, ...$publicIds]);
        $stores = $this->storeDefinitions();
        $connection = (new WebhookDelivery)->getConnection();

        return [
            'webhook_endpoints' => [
                'basis' => $stores['webhook_endpoints']['basis'],
                'rows' => $this->guardedRows(function () use ($connection, $userKey, $organisationId, $stores): Generator {
                    yield from $this->endpointRows($connection, $userKey, $organisationId, $stores['webhook_endpoints']);
                    yield from $this->endpointSecretRows($connection, $userKey, $organisationId);
                }),
            ],
            'webhook_deliveries' => [
                'basis' => $stores['webhook_deliveries']['basis'],
                'rows' => $this->guardedRows(fn (): Generator => $this->deliveryRows(
                    $this->deliveries($connection, $userKey, $subjectPublicIds, $organisationId, $stores['webhook_deliveries']),
                    $userKey, $subjectPublicIds, $stores['webhook_deliveries'], $connection,
                )),
            ],
            'webhook_delivery_attempts' => [
                'basis' => $stores['webhook_delivery_attempts']['basis'],
                'rows' => $this->guardedRows(fn (): Generator => $this->attemptRows(
                    $this->attempts($connection, $userKey, $subjectPublicIds, $organisationId, $stores['webhook_delivery_attempts']),
                    $userKey, $subjectPublicIds, $stores['webhook_delivery_attempts'],
                )),
            ],
        ];
    }

    /**
     * @param  Closure(): Generator<int, ExportRow>  $read
     * @return Generator<int, ExportRow>
     *
     * @throws RuntimeException when a store cannot be read; the message carries no personal value
     */
    private function guardedRows(Closure $read): Generator
    {
        try {
            // Values only: a store that reads two sources would repeat their
            // keys, and iterator_to_array() would then drop rows silently.
            foreach ($read() as $row) {
                yield $row;
            }
        } catch (PDOException) {
            // Laravel errors interpolate every binding, which includes the
            // subject's ids.
            throw new RuntimeException('Outbound export database operation failed.');
        }
    }

    /**
     * @param  ExportRowStream  $store
     * @return ExportStore
     */
    private function collect(#[SensitiveParameter] array $store): array
    {
        return ['basis' => $store['basis'], 'rows' => iterator_to_array($store['rows'], preserve_keys: false)];
    }

    /**
     * @param  array<mixed>  $publicIds
     */
    private function validate(
        #[SensitiveParameter] string $userPublicId,
        #[SensitiveParameter] array $publicIds,
    ): void {
        foreach ([$userPublicId, ...$publicIds] as $publicId) {
            if (! is_string($publicId) || ! Str::isUuid($publicId)) {
                throw new InvalidArgumentException('Outbound export public ids must be UUIDs.');
            }
        }
    }

    /**
     * The user columns are bigint foreign keys: a textual key matches no row,
     * and comparing it would let MySQL coerce it to another user's id.
     */
    private function numericUserKey(#[SensitiveParameter] string $userId): ?int
    {
        return ctype_digit($userId) && (string) (int) $userId === $userId ? (int) $userId : null;
    }

    /**
     * Endpoint reference rows, then header presence rows, then secret
     * presence rows. Each source is keyset-paged so a person with many
     * endpoints never hydrates the whole set. Soft-deleted endpoints stay
     * in scope, as the eraser still unlinks them.
     *
     * @param  EndpointDefinition  $store
     * @return Generator<int, ExportRow>
     */
    private function endpointRows(ConnectionInterface $connection, ?int $userKey, ?string $organisationId, array $store): Generator
    {
        $ownedEndpointsQuery = $this->ownedEndpointsQuery($connection, $userKey, $organisationId, $store);
        $matchingIdCeiling = $ownedEndpointsQuery?->clone()->max('webhook_endpoints.id');

        foreach ($this->ownedEndpoints($ownedEndpointsQuery?->clone(), $matchingIdCeiling) as $endpoint) {
            $this->recordId($endpoint);
            // An endpoint belongs to the organisation, not to the person who
            // created it: only the authorship reference is theirs.
            $createdAt = $endpoint->created_at ?? null;
            yield [
                'basis' => self::OBSERVED,
                'type' => 'webhook_endpoint',
                'public_id' => $this->identifier($endpoint->public_id ?? null),
                'action' => 'created',
                'at' => $this->actionAt($createdAt, $createdAt),
            ];
        }

        foreach ($this->ownedEndpoints($ownedEndpointsQuery?->clone(), $matchingIdCeiling) as $endpoint) {
            $this->recordId($endpoint);

            if (! $this->hasValue($endpoint->headers ?? null)) {
                continue;
            }

            yield [
                'basis' => self::PROVIDED,
                'type' => 'webhook_endpoint_headers',
                'public_id' => $this->identifier($endpoint->public_id ?? null),
                'field' => 'headers',
                'value' => null,
                'secret' => true,
            ];
        }
    }

    /**
     * @param  EndpointDefinition  $store
     */
    private function ownedEndpointsQuery(ConnectionInterface $connection, ?int $userKey, ?string $organisationId, array $store): ?Builder
    {
        if ($userKey === null) {
            return null;
        }

        return $connection->table('webhook_endpoints')
            ->select($store['columns'])
            ->where('webhook_endpoints.created_by', $userKey)
            ->when($organisationId !== null, fn (Builder $query): Builder => $query->where('webhook_endpoints.organisation_id', $organisationId));
    }

    /**
     * @return LazyCollection<int, stdClass>
     */
    private function ownedEndpoints(?Builder $endpointsQuery, mixed $matchingIdCeiling): LazyCollection
    {
        if ($endpointsQuery === null || $matchingIdCeiling === null) {
            return LazyCollection::empty();
        }

        return $endpointsQuery
            ->where('webhook_endpoints.id', '<=', $matchingIdCeiling)
            ->lazyById($this->collectionPageSize->rows, 'webhook_endpoints.id', 'id');
    }

    /**
     * Only the endpoints the person created are in scope, so a secret row of
     * somebody else's endpoint is never selected. The person-configured
     * headers and webhook secret get a presence row; public-key halves and KMS
     * references are internal signing material and are not read at all. The
     * secret query repeats the authorship and organisation predicates through
     * the endpoint: one moved to another organisation (or handed to someone
     * else) since the endpoints were read must not leak its new secrets.
     *
     * Secrets are correlated by join and keyset page, never by a full
     * endpoint id list.
     *
     * @return Generator<int, ExportRow> presence-only rows; no secret value is read into the export
     */
    private function endpointSecretRows(ConnectionInterface $connection, ?int $userKey, ?string $organisationId): Generator
    {
        if ($userKey === null) {
            return;
        }

        $secretsQuery = $connection->table('webhook_endpoint_secrets')
            ->join('webhook_endpoints', 'webhook_endpoints.id', '=', 'webhook_endpoint_secrets.endpoint_id')
            ->select(['webhook_endpoint_secrets.id', 'webhook_endpoint_secrets.public_id', 'webhook_endpoint_secrets.secret'])
            ->where('webhook_endpoints.created_by', $userKey)
            ->when($organisationId !== null, fn (Builder $query): Builder => $query->where('webhook_endpoints.organisation_id', $organisationId));
        $matchingIdCeiling = $secretsQuery->clone()->max('webhook_endpoint_secrets.id');

        if ($matchingIdCeiling === null) {
            return;
        }

        $secrets = $secretsQuery
            ->where('webhook_endpoint_secrets.id', '<=', $matchingIdCeiling)
            ->lazyById($this->collectionPageSize->rows, 'webhook_endpoint_secrets.id', 'id');

        foreach ($secrets as $secret) {
            $this->recordId($secret);

            if (! $this->hasValue($secret->secret ?? null)) {
                continue;
            }

            yield [
                'basis' => self::PROVIDED,
                'type' => 'webhook_endpoint_secret',
                'public_id' => $this->identifier($secret->public_id ?? null),
                'field' => 'secret',
                'value' => null,
                'secret' => true,
            ];
        }
    }

    /**
     * The subject's deliveries plus the ones they asked to redeliver, whoever
     * the delivery is about.
     *
     * @param  list<string>  $subjectPublicIds
     * @param  StoreDefinition  $store
     * @return LazyCollection<int, stdClass>
     */
    private function deliveries(ConnectionInterface $connection, ?int $userKey, array $subjectPublicIds, ?string $organisationId, array $store): LazyCollection
    {
        $deliveriesQuery = $connection->table('webhook_deliveries')
            ->select(['id', ...$store['columns']])
            ->where(function (Builder $ownQuery) use ($subjectPublicIds, $userKey): void {
                $ownQuery->whereIn('webhook_deliveries.subject_public_id', $subjectPublicIds);

                if ($userKey !== null) {
                    $ownQuery->orWhere(fn (Builder $query): Builder => $query
                        ->where('webhook_deliveries.next_attempt_triggered_by', $userKey)
                        ->orWhere('webhook_deliveries.claimed_triggered_by', $userKey));
                }
            })
            ->when($organisationId !== null, fn (Builder $query): Builder => $query->where('webhook_deliveries.organisation_id', $organisationId));
        $matchingIdCeiling = $deliveriesQuery->clone()->max('webhook_deliveries.id');

        if ($matchingIdCeiling === null) {
            return LazyCollection::empty();
        }

        return $deliveriesQuery
            ->where('webhook_deliveries.id', '<=', $matchingIdCeiling)
            ->lazyById(min(self::DELIVERY_BATCH_SIZE, $this->collectionPageSize->rows), 'webhook_deliveries.id', 'id');
    }

    /**
     * The attempts the person triggered and every attempt of a delivery about
     * them, whoever triggered it: exactly the rows the eraser scrubs.
     *
     * @param  list<string>  $subjectPublicIds
     * @param  StoreDefinition  $store
     * @return LazyCollection<int, stdClass>
     */
    private function attempts(ConnectionInterface $connection, ?int $userKey, array $subjectPublicIds, ?string $organisationId, array $store): LazyCollection
    {
        $columns = array_map(static fn (string $column): string => "webhook_delivery_attempts.{$column}", $store['columns']);

        $attemptsQuery = $connection->table('webhook_delivery_attempts')
            ->join('webhook_deliveries', 'webhook_deliveries.id', '=', 'webhook_delivery_attempts.delivery_id')
            ->select(['webhook_delivery_attempts.id', ...$columns, 'webhook_deliveries.subject_public_id'])
            ->where(fn (Builder $ownQuery): Builder => $ownQuery
                ->whereIn('webhook_deliveries.subject_public_id', $subjectPublicIds)
                ->when($userKey !== null, fn (Builder $query): Builder => $query->orWhere('webhook_delivery_attempts.triggered_by', $userKey)))
            ->when($organisationId !== null, fn (Builder $query): Builder => $query->where('webhook_deliveries.organisation_id', $organisationId));
        $matchingIdCeiling = $attemptsQuery->clone()->max('webhook_delivery_attempts.id');

        if ($matchingIdCeiling === null) {
            return LazyCollection::empty();
        }

        return $attemptsQuery
            ->where('webhook_delivery_attempts.id', '<=', $matchingIdCeiling)
            ->lazyById($this->collectionPageSize->rows, 'webhook_delivery_attempts.id', 'id');
    }

    /**
     * @param  iterable<stdClass>  $deliveries
     * @param  list<string>  $subjectPublicIds
     * @param  StoreDefinition  $store
     * @return Generator<int, ExportRow>
     */
    private function deliveryRows(iterable $deliveries, ?int $userKey, array $subjectPublicIds, array $store, Connection $connection): Generator
    {
        foreach ($deliveries as $delivery) {
            $this->recordId($delivery);

            if (! $this->isAboutSubject($delivery, $subjectPublicIds)) {
                // The body belongs to somebody else, so the person's only
                // connection is the redelivery request or claim they made.
                if ($this->matchesUserKey($delivery->next_attempt_triggered_by ?? null, $userKey)) {
                    yield $this->referenceRow('webhook_delivery', $delivery, 'requested_redelivery', $delivery->updated_at ?? null, $delivery->created_at ?? null);
                }

                if ($this->matchesUserKey($delivery->claimed_triggered_by ?? null, $userKey)) {
                    yield $this->referenceRow('webhook_delivery', $delivery, 'claimed_redelivery', $delivery->updated_at ?? null, $delivery->created_at ?? null);
                }

                continue;
            }

            $row = $this->row($delivery, $store);
            unset($row['next_attempt_triggered_by'], $row['claimed_triggered_by'], $row['endpoint_id'], $row['payload_hash']);
            $row['subject_public_id'] = strtolower($this->identifier($delivery->subject_public_id ?? null));
            $row['payload'] = $this->decryptPayload($delivery, $connection);
            yield $row;
        }
    }

    /**
     * @param  iterable<stdClass>  $attempts
     * @param  list<string>  $subjectPublicIds
     * @param  StoreDefinition  $store
     * @return Generator<int, ExportRow>
     */
    private function attemptRows(iterable $attempts, ?int $userKey, array $subjectPublicIds, array $store): Generator
    {
        foreach ($attempts as $attempt) {
            $this->recordId($attempt);

            if (! $this->isAboutSubject($attempt, $subjectPublicIds)) {
                if ($this->matchesUserKey($attempt->triggered_by ?? null, $userKey)) {
                    yield $this->referenceRow('webhook_delivery_attempt', $attempt, 'triggered_attempt', $attempt->attempted_at ?? null, $attempt->created_at ?? null);
                }

                continue;
            }

            // Receiver response headers can echo a credential or a customer
            // reference. They are neither person-provided nor exportable, so
            // the column is omitted from the store definition entirely; the
            // eraser still clears it.
            $row = $this->row($attempt, $store);
            unset($row['triggered_by']);
            yield $row;
        }
    }

    /**
     * @param  StoreDefinition  $store
     * @return ExportRow
     */
    private function row(stdClass $record, array $store): array
    {
        $row = [];

        foreach ($store['columns'] as $column) {
            $row[$column] = $this->value($record, $column, $store);
        }

        return $row;
    }

    /**
     * @param  StoreDefinition  $store
     */
    private function value(stdClass $record, string $column, array $store): int|float|string|bool|null
    {
        /** @var mixed $value */
        $value = $record->{$column} ?? null;

        if ($value === null) {
            return null;
        }

        if (in_array($column, $store['instants'], true)) {
            return $this->instant($value);
        }

        if (in_array($column, $store['integers'], true)) {
            return $this->integer($value);
        }

        return $this->scalar($value);
    }

    /**
     * Database drivers return integer columns as ints or as text. Text is read
     * with PHP's integer semantics, as the export's scalar normalisation does
     * for every other driver-specific representation.
     *
     * @throws RuntimeException when the column is neither an int nor text; the message carries no value
     */
    private function integer(mixed $value): int
    {
        if (is_int($value)) {
            return $value;
        }

        if (is_string($value)) {
            return (int) $value;
        }

        throw new RuntimeException('Outbound export found a non-integer value.');
    }

    /**
     * @return ExportRow
     */
    private function referenceRow(string $type, stdClass $record, string $action, mixed $at, mixed $fallback): array
    {
        return [
            'type' => $type,
            'public_id' => $this->identifier($record->public_id ?? null),
            'action' => $action,
            'at' => $this->actionAt($at, $fallback),
        ];
    }

    /**
     * @param  list<string>  $subjectPublicIds
     */
    private function isAboutSubject(stdClass $record, array $subjectPublicIds): bool
    {
        $subjectPublicId = $record->subject_public_id ?? null;

        return is_string($subjectPublicId) && in_array(strtolower($subjectPublicId), $subjectPublicIds, true);
    }

    private function matchesUserKey(mixed $storedUserKey, ?int $userKey): bool
    {
        if ($userKey === null || (! is_int($storedUserKey) && ! is_string($storedUserKey))) {
            return false;
        }

        return (string) $storedUserKey === (string) $userKey;
    }

    private function hasValue(mixed $value): bool
    {
        return is_string($value) ? trim($value) !== '' : $value !== null;
    }

    /**
     * @throws RuntimeException when the stored id is not text; the message carries no value
     */
    private function identifier(mixed $value): string
    {
        if (! is_string($value) || $value === '') {
            throw new RuntimeException('Outbound export found a malformed public id.');
        }

        return $value;
    }

    /**
     * @throws RuntimeException when the stored id is not usable; the message carries no value
     */
    private function recordId(stdClass $record): int|string
    {
        /** @var mixed $value */
        $value = $record->id ?? null;

        if (is_int($value) || (is_string($value) && $value !== '')) {
            return $value;
        }

        throw new RuntimeException('Outbound export found a malformed row id.');
    }

    /**
     * @throws RuntimeException when no time names the action; the message carries no value
     */
    private function actionAt(mixed $value, mixed $fallback): string
    {
        $selected = $value ?? $fallback;

        if ($selected === null) {
            throw new RuntimeException('Outbound export found an action without a timestamp.');
        }

        return $this->instant($selected);
    }

    /**
     * @throws RuntimeException when the stored body is not encrypted text, cannot be decrypted
     *                          for this row or does not match its digest; the message carries
     *                          no body or ciphertext
     */
    private function decryptPayload(stdClass $delivery, Connection $connection): ?string
    {
        $ciphertext = $delivery->payload ?? null;

        if ($ciphertext === null) {
            return null;
        }

        if (! is_string($ciphertext)) {
            throw new RuntimeException('Outbound export could not decrypt a delivery payload.');
        }

        try {
            // The model's cast, so the export reads exactly what a send would.
            $rawBody = VersionedEncryptedCast::decrypt($ciphertext, VersionedEncryptedCast::rowContext('webhook_deliveries', 'payload', (array) $delivery), $connection);
            $isStoredBody = (new WebhookDelivery)->forceFill(['payload_hash' => $delivery->payload_hash ?? null])->payloadMatches($rawBody);
        } catch (Throwable) {
            // The framework's message can quote the stored value.
            throw new RuntimeException('Outbound export could not decrypt a delivery payload.');
        }

        if (! $isStoredBody) {
            throw new RuntimeException('Outbound export found a delivery payload that does not match its digest.');
        }

        return $rawBody;
    }

    /**
     * @throws RuntimeException when the stored value is not a readable timestamp;
     *                          the message carries no value
     */
    private function instant(mixed $value): string
    {
        if ($value instanceof DateTimeInterface) {
            return $value->format(DateTimeInterface::RFC3339);
        }

        if (! is_string($value)) {
            throw new RuntimeException('Outbound export found a malformed timestamp.');
        }

        try {
            // A dateTime column has no zone: PHP writes UTC, so PHP reads it
            // back in UTC whatever the product's app.timezone happens to be.
            return (new DateTimeImmutable($value, new DateTimeZone('UTC')))->format(DateTimeInterface::RFC3339);
        } catch (Throwable) {
            // A parser's message quotes the malformed value.
            throw new RuntimeException('Outbound export found a malformed timestamp.');
        }
    }

    private function scalar(mixed $value): int|float|string|bool
    {
        if (is_scalar($value)) {
            return $value;
        }

        return $this->json($value);
    }

    private function json(mixed $value): string
    {
        try {
            // Query builders return JSON columns as their stored text; a
            // decoded value from a custom driver becomes that same JSON text.
            return json_encode($value, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new RuntimeException('Outbound export found a value that is not JSON encodable.');
        }
    }
}
