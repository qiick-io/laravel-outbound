<?php

declare(strict_types=1);

namespace Qiick\Outbound\Tests\Export;

use DateTimeImmutable;
use Generator;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Qiick\Outbound\Data\CollectionPageSizeData;
use Qiick\Outbound\Enums\WebhookDeliveryStatusEnum;
use Qiick\Outbound\Events\SubjectErasedEvent;
use Qiick\Outbound\Export\OutboundExporter;
use Qiick\Outbound\Models\WebhookDelivery;
use Qiick\Outbound\Models\WebhookDeliveryAttempt;
use Qiick\Outbound\Models\WebhookEndpoint;
use ReflectionMethod;
use RuntimeException;
use SensitiveParameter;

/*
 * Package rules for the F37 export: the same three stores and row selections as
 * the eraser, only public and permitted values, decrypted personal bodies, and
 * no write or event. The fleet-shaped X1–X7 checks live beside this file.
 */

beforeEach(function (): void {
    $this->exporter = app(OutboundExporter::class);
});

it('resolves from the container without arguments', function (): void {
    expect($this->exporter)->toBeInstanceOf(OutboundExporter::class);
});

it('returns every store with the observed basis and no rows for an empty subject', function (): void {
    expect($this->exporter->export('999', '27b11982-b527-4c4d-8e35-7f8f4acbff1b'))->toBe([
        'webhook_endpoints' => ['basis' => 'observed', 'rows' => []],
        'webhook_deliveries' => ['basis' => 'observed', 'rows' => []],
        'webhook_delivery_attempts' => ['basis' => 'observed', 'rows' => []],
    ]);
});

it('exports an endpoint the person created as a reference, with secret presence only', function (): void {
    $person = exportMakePerson();
    $endpoint = exportSeedEndpoint($person, [
        'name' => 'Luca’s endpoint',
        'description' => 'crm',
        'url' => 'https://receiver.test/hook',
        'headers' => ['Authorization' => 'Bearer personal-token'],
    ]);
    $secretPublicId = (string) Str::uuid();
    exportSeedSecret($endpoint, $secretPublicId, 'whsec_secret-value');

    $result = $this->exporter->export($person->userId, $person->userPublicId);
    $rows = $result['webhook_endpoints']['rows'];

    expect($rows)->toHaveCount(3);
    expect(exportRowBy($rows, 'type', 'webhook_endpoint'))->toBe([
        'basis' => 'observed',
        'type' => 'webhook_endpoint',
        'public_id' => $endpoint->public_id,
        'action' => 'created',
        'at' => '2026-11-30T12:00:00+00:00',
    ]);
    expect(exportRowBy($rows, 'field', 'headers'))->toBe([
        'basis' => 'provided',
        'type' => 'webhook_endpoint_headers',
        'public_id' => $endpoint->public_id,
        'field' => 'headers',
        'value' => null,
        'secret' => true,
    ]);
    expect(exportRowBy($rows, 'field', 'secret'))->toBe([
        'basis' => 'provided',
        'type' => 'webhook_endpoint_secret',
        'public_id' => $secretPublicId,
        'field' => 'secret',
        'value' => null,
        'secret' => true,
    ]);
    expect($result['webhook_endpoints']['basis'])->toBe('observed');
    $encoded = json_encode($result, JSON_THROW_ON_ERROR);
    expect($encoded)->not->toContain('personal-token')
        ->and($encoded)->not->toContain('secret-value');
});

it('exports the person’s deliveries, decrypting only bodies about them', function (): void {
    $person = exportMakePerson();
    $endpoint = exportSeedEndpoint($person);
    $aboutThem = exportSeedDelivery($endpoint, $person, '{"name":"Luca"}');
    $redeliveredByThem = exportSeedDelivery($endpoint, exportMakePerson(), '{"name":"Somebody else"}');
    DB::table('webhook_deliveries')->where('id', $redeliveredByThem->id)->update(['next_attempt_triggered_by' => (int) $person->userId]);
    $otherPerson = exportSeedDelivery($endpoint, exportMakePerson(), '{"name":"Other"}');

    $result = $this->exporter->export($person->userId, $person->userPublicId, [$person->keyPublicId]);

    $rows = $result['webhook_deliveries']['rows'];
    $aboutRow = exportRowBy($rows, 'public_id', $aboutThem->public_id);
    $referenceRow = exportRowBy($rows, 'public_id', $redeliveredByThem->public_id);

    expect($rows)->toHaveCount(2)
        ->and($aboutRow['payload'] ?? null)->toBe('{"name":"Luca"}')
        ->and($aboutRow['subject_public_id'] ?? null)->toBe(strtolower($person->userPublicId))
        ->and($referenceRow)->toBe([
            'type' => 'webhook_delivery',
            'public_id' => $redeliveredByThem->public_id,
            'action' => 'requested_redelivery',
            'at' => '2026-11-30T12:00:00+00:00',
        ]);
    expect($aboutRow['event_type'])->toBe('order.created')
        ->and($aboutRow['attempts_count'])->toBe(1)
        ->and($aboutRow['occurred_at'])->toBe('2026-11-30T12:00:00+00:00')
        ->and($aboutRow['payload_expires_at'])->toBe('2026-12-01T12:00:00+00:00')
        ->and(exportDecodedJson($aboutRow['metadata']))->toBe(['source' => 'crm'])
        ->and($aboutRow)->not->toHaveKey('id')
        ->and($aboutRow)->not->toHaveKey('endpoint_id')
        ->and($aboutRow)->not->toHaveKey('payload_hash')
        ->and($aboutRow)->not->toHaveKey('next_attempt_triggered_by')
        ->and($aboutRow)->not->toHaveKey('claimed_triggered_by');
    $encoded = json_encode($result, JSON_THROW_ON_ERROR);
    expect($encoded)->not->toContain($otherPerson->public_id)
        ->and($encoded)->not->toContain('Somebody else');
});

it('exports records the person authored or acted on for somebody else as references only', function (): void {
    $person = exportMakePerson();
    $otherPerson = exportMakePerson();
    $endpoint = exportSeedEndpoint($person);
    $delivery = exportSeedDelivery($endpoint, $otherPerson, '{"name":"Somebody else"}');
    DB::table('webhook_deliveries')->where('id', $delivery->id)->update([
        'next_attempt_triggered_by' => (int) $person->userId,
        'claimed_triggered_by' => (int) $person->userId,
    ]);
    $attempt = exportSeedAttempt($delivery, [
        'triggered_by' => (int) $person->userId,
        'receiver_request_id' => 'other-receiver-id',
    ]);

    $result = $this->exporter->export($person->userId, $person->userPublicId);

    expect(exportRowBy($result['webhook_endpoints']['rows'], 'type', 'webhook_endpoint'))->toBe([
        'basis' => 'observed',
        'type' => 'webhook_endpoint',
        'public_id' => $endpoint->public_id,
        'action' => 'created',
        'at' => '2026-11-30T12:00:00+00:00',
    ]);
    expect(exportRowsOfType($result['webhook_deliveries']['rows'], 'webhook_delivery'))->toBe([
        [
            'type' => 'webhook_delivery',
            'public_id' => $delivery->public_id,
            'action' => 'requested_redelivery',
            'at' => '2026-11-30T12:00:00+00:00',
        ],
        [
            'type' => 'webhook_delivery',
            'public_id' => $delivery->public_id,
            'action' => 'claimed_redelivery',
            'at' => '2026-11-30T12:00:00+00:00',
        ],
    ]);
    expect(exportRowsOfType($result['webhook_delivery_attempts']['rows'], 'webhook_delivery_attempt'))->toBe([
        [
            'type' => 'webhook_delivery_attempt',
            'public_id' => $attempt->public_id,
            'action' => 'triggered_attempt',
            'at' => '2026-11-30T12:00:01+00:00',
        ],
    ]);
    $encoded = json_encode($result, JSON_THROW_ON_ERROR);
    expect($encoded)->not->toContain('Somebody else')
        ->and($encoded)->not->toContain('other-receiver-id')
        ->and($encoded)->not->toContain($otherPerson->userPublicId);
});

it('finds deliveries by lower-cased principal id, key id and redelivery triggers', function (): void {
    $person = exportMakePerson();
    $endpoint = exportSeedEndpoint($person);
    $principal = exportSeedDelivery($endpoint, $person, '{}');
    $key = exportSeedDelivery($endpoint, exportMakePerson(), '{}');
    $key->forceFill(['subject_public_id' => strtolower($person->keyPublicId)])->save();
    $triggered = exportSeedDelivery($endpoint, exportMakePerson(), '{}');
    DB::table('webhook_deliveries')->where('id', $triggered->id)->update(['next_attempt_triggered_by' => (int) $person->userId]);
    $claimed = exportSeedDelivery($endpoint, exportMakePerson(), '{}');
    DB::table('webhook_deliveries')->where('id', $claimed->id)->update(['claimed_triggered_by' => (int) $person->userId]);

    $rows = $this->exporter->export($person->userId, strtoupper($person->userPublicId), [strtoupper($person->keyPublicId)])['webhook_deliveries']['rows'];

    expect(array_column($rows, 'public_id'))->toEqualCanonicalizing([
        $principal->public_id,
        $key->public_id,
        $triggered->public_id,
        $claimed->public_id,
    ]);
});

it('exports attempts triggered by the person and attempts of deliveries about them', function (): void {
    $person = exportMakePerson();
    $endpoint = exportSeedEndpoint($person);
    $delivery = exportSeedDelivery($endpoint, $person, '{}');
    $theirAttempt = exportSeedAttempt($delivery, [
        'triggered_by' => (int) $person->userId,
        'receiver_request_id' => 'receiver-request-one',
    ]);
    $automatedAttempt = exportSeedAttempt($delivery, ['attempt' => 2, 'triggered_by' => null]);
    $unrelatedDelivery = exportSeedDelivery($endpoint, exportMakePerson(), '{}');
    exportSeedAttempt($unrelatedDelivery, ['triggered_by' => null]);

    $rows = exportFullRows($this->exporter->export($person->userId, $person->userPublicId)['webhook_delivery_attempts']['rows']);

    expect($rows)->toHaveCount(2)
        ->and(array_column($rows, 'public_id'))->toEqualCanonicalizing([$theirAttempt->public_id, $automatedAttempt->public_id]);
    $theirRow = exportRowBy($rows, 'public_id', $theirAttempt->public_id);
    expect($theirRow['attempt'])->toBe(1)
        ->and($theirRow['status'])->toBe('delivered')
        ->and($theirRow['http_status'])->toBe(200)
        // The receiver's request id and the pinned address are not exported.
        ->and($theirRow)->not->toHaveKey('receiver_request_id')
        ->and($theirRow)->not->toHaveKey('pinned_address')
        ->and($theirRow)->not->toHaveKey('response_headers')
        ->and($theirRow['signature_schemes'])->toBe('v1')
        ->and($theirRow['attempted_at'])->toBe('2026-11-30T12:00:01+00:00')
        ->and($theirRow)->not->toHaveKey('id')
        ->and($theirRow)->not->toHaveKey('delivery_id')
        ->and($theirRow)->not->toHaveKey('triggered_by');
});

it('exports an attempt the person triggered on somebody else’s delivery as a reference only', function (): void {
    $person = exportMakePerson();
    $endpoint = exportSeedEndpoint($person);
    $unrelatedDelivery = exportSeedDelivery($endpoint, exportMakePerson(), '{"name":"Somebody else"}');
    $attempt = exportSeedAttempt($unrelatedDelivery, ['triggered_by' => (int) $person->userId]);
    exportSeedAttempt($unrelatedDelivery, ['attempt' => 2, 'triggered_by' => null]);

    $rows = $this->exporter->export($person->userId, $person->userPublicId)['webhook_delivery_attempts']['rows'];

    expect($rows)->toHaveCount(1)
        ->and($rows[0])->toBe([
            'type' => 'webhook_delivery_attempt',
            'public_id' => $attempt->public_id,
            'action' => 'triggered_attempt',
            'at' => '2026-11-30T12:00:01+00:00',
        ]);
    expect(json_encode($rows, JSON_THROW_ON_ERROR))
        ->not->toContain('Somebody else')
        ->and(json_encode($rows, JSON_THROW_ON_ERROR))->not->toContain('receiver-request-one');
});

it('includes soft-deleted endpoints and deliveries about the person', function (): void {
    $person = exportMakePerson();
    $endpoint = exportSeedEndpoint($person);
    $endpoint->delete();
    exportSeedDelivery($endpoint, $person, '{}');

    $result = $this->exporter->export($person->userId, $person->userPublicId);

    expect(exportRowBy($result['webhook_endpoints']['rows'], 'type', 'webhook_endpoint'))->not->toBeNull()
        ->and($result['webhook_deliveries']['rows'])->toHaveCount(1)
        ->and($result['webhook_deliveries']['rows'][0]['payload'])->toBe('{}');
});

it('refuses to export a body moved from another place or without its own digest', function (string $change, string $message): void {
    $person = exportMakePerson();
    $endpoint = exportSeedEndpoint($person);
    $delivery = exportSeedDelivery($endpoint, $person, '{}');
    $otherDelivery = exportSeedDelivery($endpoint, exportMakePerson(), '{"name":"Somebody else"}');
    DB::table('webhook_deliveries')->where('id', $delivery->id)->update(match ($change) {
        'body and digest of another row' => (array) DB::table('webhook_deliveries')->where('id', $otherDelivery->id)->first(['payload', 'payload_hash']),
        'missing digest' => ['payload_hash' => null],
        'digest of another body' => ['payload_hash' => hash('sha256', 'x')],
    });

    expect(fn () => $this->exporter->export($person->userId, $person->userPublicId))->toThrow(RuntimeException::class, $message);
})->with([
    ['body and digest of another row', 'Outbound export could not decrypt a delivery payload.'],
    ['missing digest', 'Outbound export found a delivery payload that does not match its digest.'],
    ['digest of another body', 'Outbound export found a delivery payload that does not match its digest.'],
]);

it('keeps a nested payload body as JSON text', function (): void {
    $person = exportMakePerson();
    $endpoint = exportSeedEndpoint($person);
    exportSeedDelivery($endpoint, $person, '{"nested":{"a":1}}');

    $row = $this->exporter->export($person->userId, $person->userPublicId)['webhook_deliveries']['rows'][0];

    expect($row['payload'])->toBe('{"nested":{"a":1}}');
});

it('exports the full public row shape with scalar-normalised values', function (): void {
    $person = exportMakePerson();
    $endpoint = exportSeedEndpoint($person, [
        'description' => 'desc',
        'disabled_at' => DateTimeImmutable::createFromFormat('Y-m-d H:i:s', '2026-11-30 12:01:00'),
        'disabled_reason' => 'manual',
        'failing_since' => DateTimeImmutable::createFromFormat('Y-m-d H:i:s', '2026-11-30 12:02:00'),
        'last_success_at' => DateTimeImmutable::createFromFormat('Y-m-d H:i:s', '2026-11-30 12:03:00'),
        'last_failure_at' => DateTimeImmutable::createFromFormat('Y-m-d H:i:s', '2026-11-30 12:04:00'),
        'rate_window_started_at' => DateTimeImmutable::createFromFormat('Y-m-d H:i:s', '2026-11-30 12:05:00'),
        'rate_window_attempts' => 3,
        'throttled_at' => DateTimeImmutable::createFromFormat('Y-m-d H:i:s', '2026-11-30 12:06:00'),
        'deleted_at' => DateTimeImmutable::createFromFormat('Y-m-d H:i:s', '2026-11-30 12:07:00'),
    ]);
    $delivery = exportSeedDelivery($endpoint, $person, '{"a":1}', [
        'claimed_until' => DateTimeImmutable::createFromFormat('Y-m-d H:i:s', '2026-11-30 12:06:00'),
        'exhausted_reason' => 'max_attempts',
        'redelivery_requests' => 2,
        'last_http_status' => 500,
        'last_error' => 'boom',
    ]);
    $attempt = exportSeedAttempt($delivery, [
        'pinned_address' => '203.0.113.10',
        'error_code' => 'timeout',
        'error_message' => 'boom',
        'retry_after_seconds' => 30,
        'secret_public_ids' => ['sec_1'],
        'trace_id' => str_repeat('a', 32),
    ]);

    // The exporter must cast integer columns even when a driver hands them
    // back as text. SQLite keeps a suffixed string as text in an integer
    // column; strict engines coerce non-numeric text, so they get numeric
    // strings and still exercise the same normalised export path.
    $textSuffix = DB::connection()->getDriverName() === 'sqlite' ? 'x' : '';
    DB::table('webhook_endpoints')->where('id', $endpoint->id)->update([
        'consecutive_failures' => '0'.$textSuffix,
        'timeout_seconds' => '10'.$textSuffix,
        'max_concurrency' => '4'.$textSuffix,
        'rate_limit_per_minute' => '60'.$textSuffix,
        'rate_window_attempts' => '3'.$textSuffix,
        'max_attempts' => '4'.$textSuffix,
    ]);
    DB::table('webhook_deliveries')->where('id', $delivery->id)->update([
        'attempts_count' => '1'.$textSuffix,
        'max_attempts' => '4'.$textSuffix,
        'redelivery_requests' => '2'.$textSuffix,
        'last_http_status' => '500'.$textSuffix,
        'payload_bytes' => '7'.$textSuffix,
    ]);
    DB::table('webhook_delivery_attempts')->where('id', $attempt->id)->update([
        'attempt' => '1'.$textSuffix,
        'webhook_timestamp' => '1795702800'.$textSuffix,
        'http_status' => '200'.$textSuffix,
        'retry_after_seconds' => '30'.$textSuffix,
        'response_bytes' => '12'.$textSuffix,
        'duration_ms' => '34'.$textSuffix,
    ]);

    $result = $this->exporter->export($person->userId, $person->userPublicId);

    expect(exportFullRows($result['webhook_endpoints']['rows']))->toBe([]);
    expect(exportRowBy($result['webhook_endpoints']['rows'], 'type', 'webhook_endpoint'))->toBe([
        'basis' => 'observed',
        'type' => 'webhook_endpoint',
        'public_id' => $endpoint->public_id,
        'action' => 'created',
        'at' => '2026-11-30T12:00:00+00:00',
    ]);
    $deliveryRow = $result['webhook_deliveries']['rows'][0];
    $deliveryRow['metadata'] = exportDecodedJson($deliveryRow['metadata']);
    expect($deliveryRow)->toBe([
        'public_id' => $delivery->public_id,
        'event_id' => $delivery->event_id,
        'event_type' => 'order.created',
        'occurred_at' => '2026-11-30T12:00:00+00:00',
        'payload_version' => 'v1',
        'status' => 'pending',
        'attempts_count' => 1,
        'max_attempts' => 4,
        'next_attempt_at' => '2026-11-30T12:00:05+00:00',
        'claimed_until' => '2026-11-30T12:06:00+00:00',
        'exhausted_reason' => 'max_attempts',
        'next_attempt_trigger' => 'schedule',
        'redelivery_requests' => 2,
        'last_attempt_at' => '2026-11-30T12:00:01+00:00',
        'delivered_at' => '2026-11-30T12:00:01+00:00',
        'last_http_status' => 500,
        'last_error' => 'boom',
        'payload' => '{"a":1}',
        'payload_bytes' => 7,
        'payload_expires_at' => '2026-12-01T12:00:00+00:00',
        'trigger' => 'event',
        'subject_public_id' => strtolower($person->userPublicId),
        'metadata' => ['source' => 'crm'],
        'created_at' => '2026-11-30T12:00:00+00:00',
        'updated_at' => '2026-11-30T12:00:00+00:00',
    ]);
    $attemptRows = $result['webhook_delivery_attempts']['rows'];
    $attemptRow = exportFullRows($attemptRows)[0];
    $attemptRow['metadata'] = exportDecodedJson($attemptRow['metadata']);
    $attemptRow['secret_public_ids'] = exportDecodedJson($attemptRow['secret_public_ids']);
    expect($attemptRow)->toBe([
        'public_id' => $attempt->public_id,
        'attempt' => 1,
        'trigger' => 'schedule',
        'status' => 'delivered',
        'webhook_timestamp' => 1_795_702_800,
        'signature_schemes' => 'v1',
        'secret_public_ids' => ['sec_1'],
        'http_status' => 200,
        'error_code' => 'timeout',
        'error_message' => 'boom',
        'retry_after_seconds' => 30,
        'response_bytes' => 12,
        'duration_ms' => 34,
        'trace_id' => str_repeat('a', 32),
        'attempted_at' => '2026-11-30T12:00:01+00:00',
        'next_attempt_at' => '2026-11-30T12:00:05+00:00',
        'metadata' => ['region' => 'eu'],
        'created_at' => '2026-11-30T12:00:01+00:00',
    ]);
});

it('matches the stored subject case-insensitively and exports a null payload as null', function (): void {
    $person = exportMakePerson();
    $endpoint = exportSeedEndpoint($person);
    $delivery = exportSeedDelivery($endpoint, $person, '{"a":1}');
    DB::table('webhook_deliveries')->where('id', $delivery->id)->update([
        'subject_public_id' => strtoupper($person->userPublicId),
        'next_attempt_triggered_by' => (int) $person->userId,
        'payload' => null,
    ]);

    $row = $this->exporter->export($person->userId, $person->userPublicId)['webhook_deliveries']['rows'][0];

    expect($row['public_id'])->toBe($delivery->public_id)
        ->and($row['subject_public_id'])->toBe(strtolower($person->userPublicId))
        ->and($row['payload'])->toBeNull();
});

it('does not treat a zero-padded user id as the numeric user key', function (): void {
    $person = exportMakePerson();
    exportSeedEndpoint($person);

    $result = $this->exporter->export('0'.$person->userId, $person->userPublicId);

    expect($result['webhook_endpoints']['rows'])->toBe([]);
});

it('exports no endpoint rows for a non-numeric user id while still exporting subject deliveries', function (): void {
    $person = exportMakePerson();
    $endpoint = exportSeedEndpoint($person);
    exportSeedEndpoint($person, ['created_by' => null]);
    exportSeedDelivery($endpoint, $person, '{}');

    $result = $this->exporter->export('not-a-number', $person->userPublicId);

    expect($result['webhook_endpoints']['rows'])->toBe([])
        ->and($result['webhook_deliveries']['rows'])->toHaveCount(1);
});

it('omits internal signing material and empty secrets', function (): void {
    $person = exportMakePerson();
    $endpoint = exportSeedEndpoint($person, ['headers' => null]);
    $emptyPublicId = (string) Str::uuid();
    $keyPublicId = (string) Str::uuid();
    $secretPublicId = (string) Str::uuid();
    exportSeedSecret($endpoint, $emptyPublicId, '', ['secret' => null]);
    exportSeedSecret($endpoint, $keyPublicId, '', [
        'secret' => null,
        'public_key' => encrypt('public-key', false),
        'key_ref' => 'kms/key',
    ]);
    exportSeedSecret($endpoint, $secretPublicId, 'whsec_value');

    $rows = $this->exporter->export($person->userId, $person->userPublicId)['webhook_endpoints']['rows'];

    expect($rows)->toBe([
        [
            'basis' => 'observed',
            'type' => 'webhook_endpoint',
            'public_id' => $endpoint->public_id,
            'action' => 'created',
            'at' => '2026-11-30T12:00:00+00:00',
        ],
        [
            'basis' => 'provided',
            'type' => 'webhook_endpoint_secret',
            'public_id' => $secretPublicId,
            'field' => 'secret',
            'value' => null,
            'secret' => true,
        ],
    ]);
    $encoded = json_encode($rows, JSON_THROW_ON_ERROR);
    expect($encoded)->not->toContain('public-key')
        ->and($encoded)->not->toContain('kms/key')
        ->and($encoded)->not->toContain('whsec_value')
        ->and($encoded)->not->toContain($keyPublicId)
        ->and($encoded)->not->toContain($emptyPublicId);
});

it('matches an attempt subject id in upper case when classifying its owner', function (): void {
    $person = exportMakePerson();
    $endpoint = exportSeedEndpoint($person);
    $delivery = exportSeedDelivery($endpoint, $person, '{}');
    $attempt = exportSeedAttempt($delivery, ['attempt' => 2, 'triggered_by' => null]);
    $record = DB::table('webhook_delivery_attempts')->where('id', $attempt->id)->first();
    $record->subject_public_id = strtoupper($person->userPublicId);
    $store = exportInvokePrivate('storeDefinitions', [])['webhook_delivery_attempts'];

    $rows = exportInvokePrivate('attemptRows', [
        [$record],
        null,
        [strtolower($person->userPublicId)],
        $store,
    ]);

    expect(exportFullRows($rows))->toHaveCount(1)
        ->and(exportFullRows($rows)[0]['public_id'] ?? null)->toBe($attempt->public_id);
});

it('falls back to creation time and keeps scanning reference rows', function (): void {
    $person = exportMakePerson();
    $otherPerson = exportMakePerson();
    $endpoint = exportSeedEndpoint($person);
    $definitions = exportInvokePrivate('storeDefinitions', []);

    $delivery = exportSeedDelivery($endpoint, $otherPerson, '{}');
    DB::table('webhook_deliveries')->where('id', $delivery->id)->update([
        'next_attempt_triggered_by' => (int) $person->userId,
    ]);
    $deliveryRecord = DB::table('webhook_deliveries')->where('id', $delivery->id)->first();
    $deliveryRecord->updated_at = null;
    $deliveryRows = exportInvokePrivate('deliveryRows', [
        [$deliveryRecord],
        (int) $person->userId,
        [strtolower($person->userPublicId)],
        $definitions['webhook_deliveries'],
        DB::connection(),
    ]);

    expect($deliveryRows)->toBe([[
        'type' => 'webhook_delivery',
        'public_id' => $delivery->public_id,
        'action' => 'requested_redelivery',
        'at' => '2026-11-30T12:00:00+00:00',
    ]]);

    $otherDelivery = exportSeedDelivery($endpoint, $otherPerson, '{}');
    $referenceAttempt = exportSeedAttempt($otherDelivery, ['triggered_by' => (int) $person->userId]);
    $ownDelivery = exportSeedDelivery($endpoint, $person, '{}');
    $ownAttempt = exportSeedAttempt($ownDelivery, ['attempt' => 2, 'triggered_by' => null]);
    $referenceRecord = DB::table('webhook_delivery_attempts')->where('id', $referenceAttempt->id)->first();
    $referenceRecord->attempted_at = null;
    $referenceRecord->created_at = '2026-11-30 12:00:00';
    $referenceRecord->subject_public_id = strtolower($otherPerson->userPublicId);
    $fullRecord = DB::table('webhook_delivery_attempts')->where('id', $ownAttempt->id)->first();
    $fullRecord->subject_public_id = strtolower($person->userPublicId);

    $rows = exportInvokePrivate('attemptRows', [
        [$referenceRecord, $fullRecord],
        (int) $person->userId,
        [strtolower($person->userPublicId)],
        $definitions['webhook_delivery_attempts'],
    ]);

    expect(exportRowsOfType($rows, 'webhook_delivery_attempt'))->toBe([[
        'type' => 'webhook_delivery_attempt',
        'public_id' => $referenceAttempt->public_id,
        'action' => 'triggered_attempt',
        'at' => '2026-11-30T12:00:00+00:00',
    ]])
        ->and(exportFullRows($rows))->toHaveCount(1)
        ->and(exportFullRows($rows)[0]['public_id'] ?? null)->toBe($ownAttempt->public_id);
});

it('uses the action timestamp rather than the creation timestamp for reference rows', function (): void {
    $person = exportMakePerson();
    $endpoint = exportSeedEndpoint($person);
    $otherPerson = exportMakePerson();
    $delivery = exportSeedDelivery($endpoint, $otherPerson, '{"name":"Somebody else"}', [
        'updated_at' => DateTimeImmutable::createFromFormat('Y-m-d H:i:s', '2026-11-30 12:05:00'),
    ]);
    DB::table('webhook_deliveries')->where('id', $delivery->id)->update([
        'next_attempt_triggered_by' => (int) $person->userId,
    ]);
    $attempt = exportSeedAttempt($delivery, [
        'triggered_by' => (int) $person->userId,
        'attempted_at' => DateTimeImmutable::createFromFormat('Y-m-d H:i:s', '2026-11-30 12:00:02'),
        'created_at' => DateTimeImmutable::createFromFormat('Y-m-d H:i:s', '2026-11-30 12:00:01'),
    ]);

    $result = $this->exporter->export($person->userId, $person->userPublicId);

    expect(exportRowBy($result['webhook_deliveries']['rows'], 'public_id', $delivery->public_id)['at'])
        ->toBe('2026-11-30T12:05:00+00:00')
        ->and(exportRowBy($result['webhook_delivery_attempts']['rows'], 'public_id', $attempt->public_id)['at'])
        ->toBe('2026-11-30T12:00:02+00:00');
});

it('normalises stored ids, keys and timestamps at the trust boundary', function (): void {
    expect(exportInvokePrivate('matchesUserKey', ['123', 123]))->toBeTrue()
        ->and(exportInvokePrivate('matchesUserKey', [123, 123]))->toBeTrue()
        ->and(exportInvokePrivate('matchesUserKey', [123, null]))->toBeFalse()
        ->and(exportInvokePrivate('matchesUserKey', [[], 123]))->toBeFalse()
        ->and(exportInvokePrivate('hasValue', [" \t"]))->toBeFalse()
        ->and(exportInvokePrivate('hasValue', ['']))->toBeFalse()
        ->and(exportInvokePrivate('hasValue', [null]))->toBeFalse()
        ->and(exportInvokePrivate('hasValue', [[1]]))->toBeTrue()
        ->and(exportInvokePrivate('identifier', ['public-id']))->toBe('public-id')
        ->and(exportInvokePrivate('recordId', [(object) ['id' => 7]]))->toBe(7)
        ->and(exportInvokePrivate('recordId', [(object) ['id' => '7'], 'id']))->toBe('7')
        ->and(exportInvokePrivate('actionAt', [null, '2026-11-30 12:00:00']))->toBe('2026-11-30T12:00:00+00:00')
        ->and(exportInvokePrivate('actionAt', ['2026-11-30 12:05:00', '2026-11-30 12:00:00']))->toBe('2026-11-30T12:05:00+00:00')
        ->and(exportInvokePrivate('instant', [new DateTimeImmutable('2026-11-30T12:05:00+00:00')]))->toBe('2026-11-30T12:05:00+00:00');
});

it('refuses malformed stored ids and timestamps without echoing them', function (string $method, array $arguments): void {
    try {
        exportInvokePrivate($method, $arguments);
        $this->fail('Expected a malformed stored value to be refused.');
    } catch (RuntimeException $exception) {
        expect($exception->getMessage())->toContain('Outbound export found')
            ->and($exception->getMessage())->not->toContain('not-a-date')
            ->and($exception->getMessage())->not->toContain('malformed-value');
    }
})->with([
    ['identifier', ['']],
    ['identifier', [123]],
    ['recordId', [(object) ['id' => '']]],
    ['recordId', [(object) ['id' => null]]],
    ['recordId', [(object) ['id' => []]]],
    ['actionAt', [null, null]],
    ['instant', [123]],
    ['instant', ['not-a-date']],
]);

it('streams the same rows as the array export, one block of deliveries at a time', function (): void {
    $person = exportMakePerson();
    $endpoint = exportSeedEndpoint($person);
    exportSeedSecret($endpoint, (string) Str::uuid(), 'whsec_secret-value');

    for ($index = 0; $index < 26; $index++) {
        exportSeedAttempt(exportSeedDelivery($endpoint, $person, "{\"index\":{$index}}"));
    }

    $stream = $this->exporter->stream($person->userId, $person->userPublicId);
    DB::enableQueryLog();
    $firstRow = $stream['webhook_deliveries']['rows']->current();

    // The id ceiling is one query; the first delivery page is the second.
    expect(DB::getQueryLog())->toHaveCount(2)
        ->and($firstRow['payload'])->toBe('{"index":0}');

    $collected = array_map(
        static fn (array $store): array => ['basis' => $store['basis'], 'rows' => iterator_to_array($store['rows'])],
        $stream,
    );

    // The default call of iterator_to_array() keeps the keys: a repeated one would lose a row.
    expect($collected)->toBe($this->exporter->export($person->userId, $person->userPublicId))
        ->and(array_column($collected['webhook_endpoints']['rows'], 'type'))->toContain('webhook_endpoint', 'webhook_endpoint_secret')
        ->and($collected['webhook_deliveries']['rows'])->toHaveCount(26)
        ->and($collected['webhook_delivery_attempts']['rows'])->toHaveCount(26);
});

it('takes the owned endpoint id ceiling once for the reference and header rows', function (): void {
    $person = exportMakePerson();
    exportSeedEndpoint($person, ['headers' => ['Authorization' => 'Bearer personal-token']]);
    exportSeedEndpoint($person, ['headers' => ['Authorization' => 'Bearer other-token']]);
    DB::enableQueryLog();

    $this->exporter->export($person->userId, $person->userPublicId);

    $endpointCeilingQueries = array_filter(
        DB::getQueryLog(),
        static function (array $query): bool {
            $unquotedSql = strtolower(str_replace(['"', '`'], '', $query['query']));

            return str_contains($unquotedSql, 'webhook_endpoints')
                && ! str_contains($unquotedSql, 'webhook_endpoint_secrets')
                && preg_match('/\bmax\s*\(/i', $unquotedSql) === 1;
        },
    );

    expect($endpointCeilingQueries)->toHaveCount(1);
});

it('exports every owned endpoint, secret, delivery and attempt across pages', function (): void {
    $this->app->instance(CollectionPageSizeData::class, new CollectionPageSizeData(2));
    $this->exporter = app(OutboundExporter::class);
    $person = exportMakePerson();
    $firstEndpoint = exportSeedEndpoint($person);
    exportSeedEndpoint($person);
    $decisiveEndpoint = exportSeedEndpoint($person);
    $firstSecretPublicId = (string) Str::uuid();
    $decisiveSecretPublicId = (string) Str::uuid();
    exportSeedSecret($firstEndpoint, $firstSecretPublicId, 'whsec_one');
    exportSeedSecret($decisiveEndpoint, $decisiveSecretPublicId, 'whsec_three');

    $firstDelivery = exportSeedDelivery($firstEndpoint, $person, '{"index":0}');
    exportSeedDelivery($firstEndpoint, $person, '{"index":1}');
    $decisiveDelivery = exportSeedDelivery($decisiveEndpoint, $person, '{"index":2}');
    $firstAttempt = exportSeedAttempt($firstDelivery);
    exportSeedAttempt($firstDelivery, ['attempt' => 2]);
    $decisiveAttempt = exportSeedAttempt($decisiveDelivery, ['attempt' => 3]);

    $export = $this->exporter->export($person->userId, $person->userPublicId);
    $endpointPublicIds = array_column(array_filter(
        $export['webhook_endpoints']['rows'],
        static fn (array $row): bool => ($row['type'] ?? null) === 'webhook_endpoint',
    ), 'public_id');
    $secretPublicIds = array_column(array_filter(
        $export['webhook_endpoints']['rows'],
        static fn (array $row): bool => ($row['type'] ?? null) === 'webhook_endpoint_secret',
    ), 'public_id');

    expect($endpointPublicIds)->toContain($decisiveEndpoint->public_id)
        ->and($secretPublicIds)->toContain($firstSecretPublicId)
        ->and($secretPublicIds)->toContain($decisiveSecretPublicId)
        ->and(array_column($export['webhook_deliveries']['rows'], 'public_id'))->toContain($decisiveDelivery->public_id)
        ->and(array_column($export['webhook_delivery_attempts']['rows'], 'public_id'))->toContain($firstAttempt->public_id)
        ->and(array_column($export['webhook_delivery_attempts']['rows'], 'public_id'))->toContain($decisiveAttempt->public_id)
        ->and($endpointPublicIds)->toHaveCount(3)
        ->and($export['webhook_deliveries']['rows'])->toHaveCount(3)
        ->and($export['webhook_delivery_attempts']['rows'])->toHaveCount(3);
});

it('refuses a malformed id before it streams a row', function (): void {
    $this->exporter->stream('123', 'not-a-uuid');
})->throws(InvalidArgumentException::class, 'Outbound export public ids must be UUIDs.');

it('keeps scanning later endpoint headers after an endpoint with none', function (): void {
    $person = exportMakePerson();
    exportSeedEndpoint($person, ['headers' => null]);
    $laterEndpoint = exportSeedEndpoint($person, ['headers' => ['X-Test' => 'later']]);

    expect(exportRowBy(
        $this->exporter->export($person->userId, $person->userPublicId)['webhook_endpoints']['rows'],
        'public_id',
        $laterEndpoint->public_id,
    )['type'] ?? null)->toBe('webhook_endpoint');

    expect(array_column(
        array_filter(
            $this->exporter->export($person->userId, $person->userPublicId)['webhook_endpoints']['rows'],
            static fn (array $row): bool => ($row['type'] ?? null) === 'webhook_endpoint_headers',
        ),
        'public_id',
    ))->toBe([$laterEndpoint->public_id]);
});

it('reads the first delivery page with the encrypted-body batch size', function (): void {
    $person = exportMakePerson();
    $endpoint = exportSeedEndpoint($person);

    for ($index = 0; $index < 26; $index++) {
        exportSeedDelivery($endpoint, $person, "{\"index\":{$index}}");
    }

    $stream = $this->exporter->stream($person->userId, $person->userPublicId);
    DB::enableQueryLog();
    $stream['webhook_deliveries']['rows']->current();
    $deliveryReads = array_values(array_filter(
        DB::getQueryLog(),
        static fn (array $query): bool => str_contains(strtolower(str_replace(['"', '`'], '', $query['query'])), 'from webhook_deliveries')
            && preg_match('/\blimit\b/i', $query['query']) === 1,
    ));

    expect($deliveryReads)->toHaveCount(1)
        ->and(strtolower($deliveryReads[0]['query']))->toContain('limit 25');
});

it('matches an organisation scope whatever the UUID case', function (): void {
    $person = exportMakePerson();
    $organisationId = (string) Str::uuid();
    $endpoint = exportSeedEndpoint($person, ['organisation_id' => $organisationId]);
    exportSeedDelivery($endpoint, $person, '{}', ['organisation_id' => $organisationId]);

    $result = $this->exporter->export($person->userId, $person->userPublicId, [], strtoupper($organisationId));

    expect($result['webhook_endpoints']['rows'])->not->toBeEmpty()
        ->and($result['webhook_deliveries']['rows'])->toHaveCount(1);
});

it('refuses a delivery or attempt row without a usable id', function (): void {
    $person = exportMakePerson();
    $endpoint = exportSeedEndpoint($person);
    $delivery = exportSeedDelivery($endpoint, $person, '{}');
    $attempt = exportSeedAttempt($delivery);
    $definitions = exportInvokePrivate('storeDefinitions', []);
    $deliveryRecord = DB::table('webhook_deliveries')->where('id', $delivery->id)->first();
    $attemptRecord = DB::table('webhook_delivery_attempts')->where('id', $attempt->id)->first();
    $deliveryRecord->id = null;
    $attemptRecord->id = null;
    $deliveryRecord->subject_public_id = strtolower($person->userPublicId);
    $attemptRecord->subject_public_id = strtolower($person->userPublicId);

    expect(fn () => exportInvokePrivate('deliveryRows', [
        [$deliveryRecord],
        (int) $person->userId,
        [strtolower($person->userPublicId)],
        $definitions['webhook_deliveries'],
        DB::connection(),
    ]))->toThrow(RuntimeException::class, 'Outbound export found a malformed row id.')
        ->and(fn () => exportInvokePrivate('attemptRows', [
            [$attemptRecord],
            (int) $person->userId,
            [strtolower($person->userPublicId)],
            $definitions['webhook_delivery_attempts'],
        ]))->toThrow(RuntimeException::class, 'Outbound export found a malformed row id.');
});

it('falls back to creation time for a claimed redelivery without an update time', function (): void {
    $person = exportMakePerson();
    $otherPerson = exportMakePerson();
    $endpoint = exportSeedEndpoint($person);
    $delivery = exportSeedDelivery($endpoint, $otherPerson, '{}');
    DB::table('webhook_deliveries')->where('id', $delivery->id)->update([
        'claimed_triggered_by' => (int) $person->userId,
    ]);
    $deliveryRecord = DB::table('webhook_deliveries')->where('id', $delivery->id)->first();
    $deliveryRecord->updated_at = null;
    $definitions = exportInvokePrivate('storeDefinitions', []);

    $rows = exportInvokePrivate('deliveryRows', [
        [$deliveryRecord],
        (int) $person->userId,
        [strtolower($person->userPublicId)],
        $definitions['webhook_deliveries'],
        DB::connection(),
    ]);

    expect($rows)->toBe([[
        'type' => 'webhook_delivery',
        'public_id' => $delivery->public_id,
        'action' => 'claimed_redelivery',
        'at' => '2026-11-30T12:00:00+00:00',
    ]]);
});

it('writes nothing and dispatches no event', function (): void {
    $person = exportMakePerson();
    $endpoint = exportSeedEndpoint($person);
    exportSeedDelivery($endpoint, $person, '{}');
    $before = exportSnapshot();

    Event::fake([SubjectErasedEvent::class]);

    $this->exporter->export($person->userId, $person->userPublicId);

    expect(exportSnapshot())->toBe($before);
    Event::assertNotDispatched(SubjectErasedEvent::class);
});

it('does not read or clean the cache', function (): void {
    $person = exportMakePerson();
    $endpoint = exportSeedEndpoint($person);
    exportSeedDelivery($endpoint, $person, '{}');

    Cache::shouldReceive('*')->never();

    $this->exporter->export($person->userId, $person->userPublicId);
});

it('refuses malformed public ids without echoing them', function (string $publicId): void {
    try {
        $this->exporter->export('123', $publicId);
        $this->fail('Expected an invalid public id to be refused.');
    } catch (InvalidArgumentException $exception) {
        expect($exception->getMessage())->toBe('Outbound export public ids must be UUIDs.');

        if ($publicId !== '') {
            expect($exception->getMessage())->not->toContain($publicId);
        }
    }
})->with(['not-a-uuid', '00000000-0000-0000-0000-00000000000g', '']);

it('refuses malformed additional public ids without echoing them', function (): void {
    $invalidPublicId = 'not-a-uuid-at-all';

    try {
        $this->exporter->export('123', '27b11982-b527-4c4d-8e35-7f8f4acbff1b', [$invalidPublicId]);
        $this->fail('Expected an invalid public id to be refused.');
    } catch (InvalidArgumentException $exception) {
        expect($exception->getMessage())->not->toContain($invalidPublicId);
    }
});

it('refuses an organisation that is not a UUID without echoing it', function (): void {
    $organisationId = 'secret-organisation-identifier';

    try {
        $this->exporter->export('123', '27b11982-b527-4c4d-8e35-7f8f4acbff1b', [], $organisationId);
        $this->fail('Expected an invalid organisation to be refused.');
    } catch (InvalidArgumentException $exception) {
        expect($exception->getMessage())->toBe('Outbound export organisation must be a UUID.')
            ->and($exception->getMessage())->not->toContain($organisationId);
    }
});

it('marks every argument sensitive', function (): void {
    foreach (['export', 'stream'] as $method) {
        foreach ((new ReflectionMethod(OutboundExporter::class, $method))->getParameters() as $parameter) {
            expect($parameter->getAttributes(SensitiveParameter::class))->toHaveCount(1);
        }
    }
});

it('converts an unreadable database error into a message without personal values', function (): void {
    $person = exportMakePerson();
    Schema::drop('webhook_delivery_attempts');

    try {
        $this->exporter->export($person->userId, $person->userPublicId);
        $this->fail('Expected the missing table to be reported.');
    } catch (RuntimeException $exception) {
        expect($exception->getMessage())->toBe('Outbound export database operation failed.')
            ->and($exception->getMessage())->not->toContain($person->userId)
            ->and($exception->getMessage())->not->toContain($person->userPublicId);
    }
});

/**
 * @param  list<array<string, mixed>>  $rows
 * @return array<string, mixed>|null
 */
function exportRowBy(array $rows, string $field, mixed $value): ?array
{
    foreach ($rows as $row) {
        if (($row[$field] ?? null) === $value) {
            return $row;
        }
    }

    return null;
}

/**
 * @param  list<array<string, mixed>>  $rows
 * @return list<array<string, mixed>>
 */
function exportRowsOfType(array $rows, string $type): array
{
    return array_values(array_filter($rows, fn (array $row): bool => ($row['type'] ?? null) === $type));
}

/**
 * @param  list<array<string, mixed>>  $rows
 * @return list<array<string, mixed>>
 */
function exportFullRows(array $rows): array
{
    return array_values(array_filter($rows, fn (array $row): bool => ! array_key_exists('type', $row)));
}

/**
 * JSON columns come back as text with engine-specific spacing. Assertions
 * compare the value they carry, not the database's formatting of it.
 */
function exportDecodedJson(mixed $value): mixed
{
    if (! is_string($value)) {
        return $value;
    }

    return json_decode($value, true, 512, JSON_THROW_ON_ERROR);
}

/**
 * Exercises the exporter's trust-boundary checks directly: a malformed stored
 * value is deliberately impossible to insert through the typed model path.
 *
 * @param  list<mixed>  $arguments
 */
function exportInvokePrivate(string $method, array $arguments): mixed
{
    $result = (new ReflectionMethod(OutboundExporter::class, $method))->invokeArgs(app(OutboundExporter::class), $arguments);

    // The row readers are generators.
    return $result instanceof Generator ? iterator_to_array($result, preserve_keys: false) : $result;
}

/**
 * A person with distinct values for every selection path.
 *
 * @return object{userId: string, userPublicId: string, keyPublicId: string}
 */
function exportMakePerson(): object
{
    $userId = (int) DB::table('users')->insertGetId([
        'name' => 'Person',
        'email' => 'person-'.Str::random(8).'@example.com',
        'password' => 'x',
    ]);

    return (object) [
        'userId' => (string) $userId,
        'userPublicId' => (string) Str::uuid(),
        'keyPublicId' => (string) Str::uuid(),
    ];
}

/**
 * @param  object{userId: string, userPublicId: string, keyPublicId: string}  $person
 * @param  array<string, mixed>  $overrides
 */
function exportSeedEndpoint(object $person, array $overrides = []): WebhookEndpoint
{
    $endpoint = (new WebhookEndpoint)->forceFill(array_merge([
        'created_by' => (int) $person->userId,
        'name' => 'Endpoint',
        'url' => 'https://receiver.test/hook',
        'description' => null,
        'headers' => ['X-Test' => 'personal-token'],
        'is_active' => true,
        'disabled_at' => null,
        'disabled_reason' => null,
        'failing_since' => null,
        'consecutive_failures' => 0,
        'last_success_at' => null,
        'last_failure_at' => null,
        'payload_version' => 'v1',
        'https_only' => true,
        'allow_private_hosts' => false,
        'timeout_seconds' => 10,
        'max_concurrency' => 4,
        'rate_limit_per_minute' => 60,
        'rate_window_started_at' => null,
        'rate_window_attempts' => 0,
        'throttled_at' => null,
        'retry_preset' => 'standard',
        'max_attempts' => 4,
        'auto_disable' => true,
        'verified_at' => DateTimeImmutable::createFromFormat('Y-m-d H:i:s', '2026-11-30 12:00:00'),
        'metadata' => ['note' => 'personal'],
        'created_at' => DateTimeImmutable::createFromFormat('Y-m-d H:i:s', '2026-11-30 12:00:00'),
        'updated_at' => DateTimeImmutable::createFromFormat('Y-m-d H:i:s', '2026-11-30 12:00:00'),
    ], $overrides));
    $endpoint->save();

    return $endpoint;
}

/**
 * @param  array<string, mixed>  $overrides
 */
function exportSeedSecret(WebhookEndpoint $endpoint, string $publicId, string $secretValue, array $overrides = []): void
{
    DB::table('webhook_endpoint_secrets')->insert(array_merge([
        'public_id' => $publicId,
        'endpoint_id' => $endpoint->id,
        'scheme' => 'v1',
        'secret' => encrypt($secretValue, false),
        'is_primary' => true,
        'created_at' => DateTimeImmutable::createFromFormat('Y-m-d H:i:s', '2026-11-30 12:00:00'),
        'updated_at' => DateTimeImmutable::createFromFormat('Y-m-d H:i:s', '2026-11-30 12:00:00'),
    ], $overrides));
}

/**
 * @param  object{userId: string, userPublicId: string, keyPublicId: string}  $person
 * @param  array<string, mixed>  $overrides
 */
function exportSeedDelivery(WebhookEndpoint $endpoint, object $person, string $payload, array $overrides = []): WebhookDelivery
{
    $delivery = (new WebhookDelivery)->forceFill(array_merge([
        'endpoint_id' => $endpoint->id,
        'event_id' => (string) Str::uuid(),
        'event_type' => 'order.created',
        'occurred_at' => DateTimeImmutable::createFromFormat('Y-m-d H:i:s', '2026-11-30 12:00:00'),
        'payload_version' => 'v1',
        'status' => WebhookDeliveryStatusEnum::Pending->value,
        'attempts_count' => 1,
        'max_attempts' => 4,
        'next_attempt_at' => DateTimeImmutable::createFromFormat('Y-m-d H:i:s', '2026-11-30 12:00:05'),
        'claimed_until' => null,
        'exhausted_reason' => null,
        'next_attempt_trigger' => 'schedule',
        'redelivery_requests' => 0,
        'last_attempt_at' => DateTimeImmutable::createFromFormat('Y-m-d H:i:s', '2026-11-30 12:00:01'),
        'delivered_at' => DateTimeImmutable::createFromFormat('Y-m-d H:i:s', '2026-11-30 12:00:01'),
        'payload_expires_at' => DateTimeImmutable::createFromFormat('Y-m-d H:i:s', '2026-12-01 12:00:00'),
        'trigger' => 'event',
        'subject_public_id' => strtolower($person->userPublicId),
        'metadata' => ['source' => 'crm'],
        'created_at' => DateTimeImmutable::createFromFormat('Y-m-d H:i:s', '2026-11-30 12:00:00'),
        'updated_at' => DateTimeImmutable::createFromFormat('Y-m-d H:i:s', '2026-11-30 12:00:00'),
    ], $overrides))->usePayload($payload);
    $delivery->save();

    return $delivery;
}

/**
 * @param  array<string, mixed>  $overrides
 */
function exportSeedAttempt(WebhookDelivery $delivery, array $overrides = []): WebhookDeliveryAttempt
{
    $attempt = (new WebhookDeliveryAttempt)->forceFill(array_merge([
        'delivery_id' => $delivery->id,
        'attempt' => 1,
        'trigger' => 'schedule',
        'triggered_by' => null,
        'status' => 'delivered',
        'webhook_timestamp' => 1_795_702_800,
        'signature_schemes' => 'v1',
        'secret_public_ids' => [],
        'pinned_address' => null,
        'http_status' => 200,
        'error_code' => null,
        'error_message' => null,
        'retry_after_seconds' => null,
        'response_headers' => ['content-type' => 'application/json'],
        'response_bytes' => 12,
        'duration_ms' => 34,
        'receiver_request_id' => 'receiver-request-one',
        'trace_id' => null,
        'attempted_at' => DateTimeImmutable::createFromFormat('Y-m-d H:i:s', '2026-11-30 12:00:01'),
        'next_attempt_at' => DateTimeImmutable::createFromFormat('Y-m-d H:i:s', '2026-11-30 12:00:05'),
        'metadata' => ['region' => 'eu'],
        'created_at' => DateTimeImmutable::createFromFormat('Y-m-d H:i:s', '2026-11-30 12:00:01'),
    ], $overrides));
    $attempt->save();

    return $attempt;
}

/**
 * @return array<string, list<array<string, mixed>>>
 */
function exportSnapshot(): array
{
    $snapshot = [];

    foreach (['webhook_endpoints', 'webhook_endpoint_secrets', 'webhook_subscriptions', 'webhook_deliveries', 'webhook_delivery_attempts'] as $table) {
        $snapshot[$table] = DB::table($table)->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all();
    }

    return $snapshot;
}
