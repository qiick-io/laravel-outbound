<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Connection;
use Illuminate\Database\MySqlConnection;
use Illuminate\Database\PostgresConnection;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\DB;
use Qiick\Outbound\Crypto\VersionedEncryptedCast;
use Qiick\Outbound\Export\OutboundExporter;
use Qiick\Outbound\Models\WebhookDelivery;
use Qiick\Outbound\Models\WebhookEndpoint;
use Qiick\Outbound\Models\WebhookEndpointSecret;

/*
 * Every encrypted column names its envelope version, cipher and key, so an
 * APP_KEY rotation or a cipher change reads old rows without a table rewrite.
 * A value reads only in the row and column it was written for, legacy formats
 * only while an upgrade allows them, and anything else fails closed.
 */

/**
 * Make the host encrypter use this key, previous keys and cipher, as a
 * deployment that changed `.env` would.
 *
 * @param  list<string>  $previousKeys
 */
function useEncryptionKeys(string $key, array $previousKeys = [], string $cipher = 'aes-256-cbc'): void
{
    config([
        'app.key' => 'base64:'.base64_encode($key),
        'app.previous_keys' => array_map(fn (string $previousKey): string => 'base64:'.base64_encode($previousKey), $previousKeys),
        'app.cipher' => $cipher,
    ]);
    app()->forgetInstance('encrypter');
}

/**
 * One endpoint with headers, one signing secret and one delivery body.
 *
 * @return array{endpoint: WebhookEndpoint, secret: WebhookEndpointSecret, delivery: WebhookDelivery}
 */
function encryptedOutboundRows(): array
{
    $endpoint = (new WebhookEndpoint)->forceFill([
        'url' => 'https://hooks.example.com/receive',
        'headers' => ['Authorization' => 'Bearer TOKEN123'],
    ]);
    $endpoint->save();

    $secret = $endpoint->secrets()->make()->forceFill(['secret' => 'whsec_MfKQ9r8GKYqrTwjUPD8ILPZIo2LaLaSw']);
    $secret->save();

    $delivery = $endpoint->deliveries()->make()->usePayload('{"type":"invoice.paid"}')->forceFill([
        'event_id' => 'msg_1',
        'event_type' => 'invoice.paid',
        'occurred_at' => CarbonImmutable::parse('2026-11-22 10:00:00'),
        'payload_version' => '1',
        'max_attempts' => 10,
        'payload_expires_at' => CarbonImmutable::parse('2026-12-22 10:00:00'),
    ]);
    $delivery->save();

    return ['endpoint' => $endpoint, 'secret' => $secret, 'delivery' => $delivery];
}

/**
 * @return array{headers: string, secret: string, payload: string}
 */
function storedCiphertexts(): array
{
    return [
        'headers' => (string) DB::table('webhook_endpoints')->value('headers'),
        'secret' => (string) DB::table('webhook_endpoint_secrets')->value('secret'),
        'payload' => (string) DB::table('webhook_deliveries')->value('payload'),
    ];
}

function expectDecryptedRows(): void
{
    expect(WebhookEndpoint::query()->sole()->headers)->toBe(['Authorization' => 'Bearer TOKEN123'])
        ->and(WebhookEndpointSecret::query()->sole()->secret)->toBe('whsec_MfKQ9r8GKYqrTwjUPD8ILPZIo2LaLaSw')
        ->and(WebhookDelivery::query()->sole()->payload)->toBe('{"type":"invoice.paid"}');
}

beforeEach(function (): void {
    $this->oldKey = random_bytes(32);
    $this->newKey = random_bytes(32);
    useEncryptionKeys($this->oldKey);
});

it('writes every encrypted column in the v2 envelope naming cipher and key', function (): void {
    encryptedOutboundRows();

    foreach (storedCiphertexts() as $storedValue) {
        expect($storedValue)->toMatch('/^v2:aes-256-cbc:[0-9a-f]{16}:[A-Za-z0-9+\/=]+$/')
            ->and($storedValue)->not->toContain('TOKEN123')->not->toContain('whsec_')->not->toContain('invoice');
    }

    expectDecryptedRows();
});

it('reads legacy bare Laravel payloads side by side with the current envelope while the upgrade switch is on', function (): void {
    encryptedOutboundRows();
    reopenLegacyConversion();
    config(['outbound.encryption.should_accept_legacy' => true]);
    $legacyEncrypter = new Encrypter($this->oldKey, 'aes-256-cbc');
    DB::table('webhook_endpoints')->update(['headers' => $legacyEncrypter->encryptString('{"Authorization":"Bearer TOKEN123"}')]);
    DB::table('webhook_deliveries')->update(['payload' => $legacyEncrypter->encryptString('{"type":"invoice.paid"}')]);

    expect(storedCiphertexts()['headers'])->not->toContain(':')
        ->and(storedCiphertexts()['secret'])->toStartWith('v2:');
    expectDecryptedRows();
});

it('reads rows of a previous APP_KEY by key id, and refuses them once the key is gone', function (): void {
    encryptedOutboundRows();

    useEncryptionKeys($this->newKey, [$this->oldKey]);
    expectDecryptedRows();

    useEncryptionKeys($this->newKey);
    expect(fn () => WebhookEndpointSecret::query()->sole()->secret)
        ->toThrow(DecryptException::class, 'No configured APP_KEY, APP_PREVIOUS_KEYS or OUTBOUND_PREVIOUS_KEYS entry matches the stored key id.');
});

it('reads rows of the previous cipher after app.cipher changes, and writes the new one', function (): void {
    encryptedOutboundRows();

    useEncryptionKeys($this->oldKey, cipher: 'aes-256-gcm');
    expectDecryptedRows();

    expect(VersionedEncryptedCast::encrypt('x', 'row'))->toStartWith('v2:aes-256-gcm:')
        ->and(VersionedEncryptedCast::decrypt(VersionedEncryptedCast::encrypt('x', 'row'), 'row'))->toBe('x');
});

it('fails closed on an unknown envelope version, cipher or a tampered payload', function (string $storedValue): void {
    expect(fn () => VersionedEncryptedCast::decrypt($storedValue, 'row'))->toThrow(DecryptException::class);
})->with([
    'unknown version' => fn () => 'v3'.substr(VersionedEncryptedCast::encrypt('secret', 'row'), 2),
    'unknown cipher' => fn () => str_replace(':aes-256-cbc:', ':rot13:', VersionedEncryptedCast::encrypt('secret', 'row')),
    'cipher downgraded to a shorter key' => fn () => str_replace(':aes-256-cbc:', ':aes-128-cbc:', VersionedEncryptedCast::encrypt('secret', 'row')),
    'missing payload' => fn () => 'v2:aes-256-cbc',
    'tampered payload' => fn () => substr(VersionedEncryptedCast::encrypt('secret', 'row'), 0, -4).'AAA=',
]);

it('re-encrypts legacy and previous-key rows with outbound:reencrypt, after a dry run that changes nothing', function (): void {
    encryptedOutboundRows();
    reopenLegacyConversion();
    config(['outbound.encryption.should_accept_legacy' => true]);
    DB::table('webhook_deliveries')->update(['payload' => (new Encrypter($this->oldKey, 'aes-256-cbc'))->encryptString('{"type":"invoice.paid"}')]);
    useEncryptionKeys($this->newKey, [$this->oldKey]);
    $before = storedCiphertexts();

    $this->artisan('outbound:reencrypt', ['--dry-run' => true])
        ->expectsOutput('Would re-encrypt 1 rows of webhook_endpoint_secrets.secret.')
        ->expectsOutput('Would re-encrypt 1 rows of webhook_deliveries.payload.')
        ->assertSuccessful();
    expect(storedCiphertexts())->toBe($before);

    $this->artisan('outbound:reencrypt')
        ->expectsOutput('Re-encrypted 1 rows of webhook_endpoints.headers.')
        ->assertSuccessful();

    foreach (storedCiphertexts() as $storedValue) {
        expect(VersionedEncryptedCast::isCurrent($storedValue))->toBeTrue();
    }

    // The old key can now leave APP_PREVIOUS_KEYS, and the cipher can change.
    useEncryptionKeys($this->newKey, cipher: 'aes-256-gcm');
    expectDecryptedRows();
    $this->artisan('outbound:reencrypt')->expectsOutput('Re-encrypted 1 rows of webhook_deliveries.payload.')->assertSuccessful();
    $this->artisan('outbound:reencrypt')->expectsOutput('Re-encrypted 0 rows of webhook_deliveries.payload.')->assertSuccessful();
    expect(storedCiphertexts()['secret'])->toStartWith('v2:aes-256-gcm:');
});

it('reads the encrypted rows in small batches, since a body can be as large as max_payload_bytes', function (): void {
    ['endpoint' => $endpoint, 'delivery' => $delivery] = encryptedOutboundRows();

    foreach (range(2, 26) as $number) {
        $endpoint->deliveries()->make()->usePayload('{"type":"invoice.paid"}')->forceFill([
            'event_id' => "msg_{$number}",
            'event_type' => $delivery->event_type,
            'occurred_at' => $delivery->occurred_at,
            'payload_version' => '1',
            'max_attempts' => 10,
            'payload_expires_at' => $delivery->payload_expires_at,
        ])->save();
    }
    useEncryptionKeys($this->newKey, [$this->oldKey]);
    DB::enableQueryLog();

    $this->artisan('outbound:reencrypt')->expectsOutput('Re-encrypted 26 rows of webhook_deliveries.payload.')->assertSuccessful();

    $bodyReads = array_filter(array_column(DB::getQueryLog(), 'query'), static fn (string $query): bool => preg_match('/^select .*webhook_deliveries/', $query) === 1);
    expect($bodyReads)->toHaveCount(2)->each->toEndWith('limit 25');
});

it('leaves a row it cannot decrypt unchanged and exits non-zero without printing it', function (): void {
    encryptedOutboundRows();
    useEncryptionKeys($this->newKey);
    $before = storedCiphertexts();

    $this->artisan('outbound:reencrypt')
        ->expectsOutput('1 rows of webhook_endpoint_secrets.secret could not be decrypted with APP_KEY, APP_PREVIOUS_KEYS or OUTBOUND_PREVIOUS_KEYS; they were left unchanged.')
        ->doesntExpectOutputToContain('whsec_')
        ->assertFailed();
    expect(storedCiphertexts())->toBe($before);
});

it('skips current rows and keeps going past unreadable ones', function (): void {
    $createEndpointWithHeaders = function (string $token): void {
        $endpoint = (new WebhookEndpoint)->forceFill(['url' => 'https://hooks.example.com/'.$token, 'headers' => ['Authorization' => $token]]);
        $endpoint->save();
    };
    useEncryptionKeys($this->newKey);
    $createEndpointWithHeaders('current');
    useEncryptionKeys(random_bytes(32));
    $createEndpointWithHeaders('lost');
    useEncryptionKeys($this->oldKey);
    $createEndpointWithHeaders('stale');
    useEncryptionKeys($this->newKey, [$this->oldKey]);
    $currentHeaders = DB::table('webhook_endpoints')->orderBy('id')->value('headers');

    $this->artisan('outbound:reencrypt')
        ->expectsOutput('Re-encrypted 1 rows of webhook_endpoints.headers.')
        ->expectsOutput('1 rows of webhook_endpoints.headers could not be decrypted with APP_KEY, APP_PREVIOUS_KEYS or OUTBOUND_PREVIOUS_KEYS; they were left unchanged.')
        ->assertFailed();

    $storedHeaders = DB::table('webhook_endpoints')->orderBy('id')->pluck('headers')->all();
    expect($storedHeaders[0])->toBe($currentHeaders)
        ->and(VersionedEncryptedCast::isCurrent($storedHeaders[1]))->toBeFalse()
        ->and(VersionedEncryptedCast::isCurrent($storedHeaders[2]))->toBeTrue()
        ->and(WebhookEndpoint::query()->orderByDesc('id')->firstOrFail()->headers)->toBe(['Authorization' => 'stale']);
});

it('reads and rotates across AES key sizes with the old key in OUTBOUND_PREVIOUS_KEYS', function (): void {
    encryptedOutboundRows();
    // Laravel refuses an APP_PREVIOUS_KEYS entry of another length than the new cipher needs.
    $newShortKey = random_bytes(16);
    useEncryptionKeys($newShortKey, cipher: 'aes-128-gcm');
    config(['outbound.encryption.previous_keys' => 'base64:'.base64_encode(random_bytes(32)).', base64:'.base64_encode($this->oldKey)]);

    expectDecryptedRows();
    $this->artisan('outbound:reencrypt')->expectsOutput('Re-encrypted 1 rows of webhook_endpoint_secrets.secret.')->assertSuccessful();

    config(['outbound.encryption.previous_keys' => null]);
    expectDecryptedRows();

    foreach (storedCiphertexts() as $storedValue) {
        expect($storedValue)->toStartWith('v2:aes-128-gcm:');
    }
});

it('reports a corrupt row in the current envelope instead of skipping it, in both modes', function (string $corruption): void {
    encryptedOutboundRows();
    $stored = storedCiphertexts()['secret'];
    $corrupted = match ($corruption) {
        'tampered payload' => substr($stored, 0, -8).'AAAAAAA=',
        'key id with a suffix' => preg_replace('/^(v2:aes-256-cbc:[0-9a-f]{16})/', '$1f', $stored),
    };
    DB::table('webhook_endpoint_secrets')->update(['secret' => $corrupted]);

    foreach ([['--dry-run' => true], []] as $options) {
        $this->artisan('outbound:reencrypt', $options)
            ->expectsOutput('1 rows of webhook_endpoint_secrets.secret could not be decrypted with APP_KEY, APP_PREVIOUS_KEYS or OUTBOUND_PREVIOUS_KEYS; they were left unchanged.')
            ->assertFailed();
    }

    expect(storedCiphertexts()['secret'])->toBe($corrupted)
        ->and(VersionedEncryptedCast::isCurrent($corrupted))->toBe($corruption === 'tampered payload');
})->with(['tampered payload', 'key id with a suffix']);

it('refuses to encrypt or read without an APP_KEY instead of falling back to a previous key', function (?string $appKey): void {
    $stored = VersionedEncryptedCast::encrypt('x', 'row');
    config(['app.key' => $appKey, 'app.previous_keys' => ['base64:'.base64_encode($this->oldKey)]]);

    expect(fn () => VersionedEncryptedCast::encrypt('x', 'row'))->toThrow(DecryptException::class, 'APP_KEY is not set.')
        ->and(fn () => VersionedEncryptedCast::decrypt($stored, 'row'))->toThrow(DecryptException::class, 'APP_KEY is not set.');
})->with(['missing' => null, 'blank' => '   ', 'empty' => '']);

/** The envelope of 1.0.0-rc.1 to rc.5, which did not name its row. */
function unboundEnvelope(string $key, string $plaintext): string
{
    return 'v1:aes-256-cbc:'.substr(hash_hmac('sha256', 'qiick-outbound-key-id', $key), 0, 16).':'.(new Encrypter($key, 'aes-256-cbc'))->encryptString($plaintext);
}

/** Store the three columns as 1.0.0-rc.5 did. */
function storeUnboundRows(string $key): void
{
    DB::table('webhook_endpoints')->update(['headers' => unboundEnvelope($key, '{"Authorization":"Bearer TOKEN123"}')]);
    DB::table('webhook_endpoint_secrets')->update(['secret' => unboundEnvelope($key, 'whsec_MfKQ9r8GKYqrTwjUPD8ILPZIo2LaLaSw')]);
    DB::table('webhook_deliveries')->update(['payload' => unboundEnvelope($key, '{"type":"invoice.paid"}')]);
}

it('derives the key of a value from its table, column, public id and endpoint', function (string $cipher): void {
    useEncryptionKeys($this->oldKey, cipher: $cipher);
    $rows = encryptedOutboundRows();
    $expectedPlaintexts = [
        'headers' => ['webhook_endpoints', $rows['endpoint'], '{"Authorization":"Bearer TOKEN123"}'],
        'secret' => ['webhook_endpoint_secrets', $rows['secret'], 'whsec_MfKQ9r8GKYqrTwjUPD8ILPZIo2LaLaSw'],
        'payload' => ['webhook_deliveries', $rows['delivery'], '{"type":"invoice.paid"}'],
    ];

    foreach ($expectedPlaintexts as $column => [$table, $model, $plaintext]) {
        $rowKey = hash_hkdf('sha256', $this->oldKey, 32, "qiick-outbound-v2:{$cipher}:{$table}:{$column}:{$model->public_id}".($column === 'headers' ? '' : ":{$model->endpoint_id}"));
        $laravelPayload = explode(':', storedCiphertexts()[$column])[3];

        expect((new Encrypter($rowKey, $cipher))->decryptString($laravelPayload))->toBe($plaintext);
    }
})->with(['aes-256-cbc', 'aes-256-gcm']);

it('does not read a value in another row or column, or relabelled as an older format', function (bool $isLegacyAccepted): void {
    reopenLegacyConversion();
    config(['outbound.encryption.should_accept_legacy' => $isLegacyAccepted]);
    encryptedOutboundRows();
    $stored = storedCiphertexts();
    $secondEndpoint = (new WebhookEndpoint)->forceFill(['url' => 'https://hooks.example.com/second', 'headers' => ['a' => 'b']]);
    $secondEndpoint->save();

    $isReadable = function (Closure $read): bool {
        try {
            $read();

            return true;
        } catch (DecryptException) {
            return false;
        }
    };

    DB::table('webhook_endpoints')->where('id', $secondEndpoint->id)->update(['headers' => $stored['headers']]);
    expect($isReadable(fn () => $secondEndpoint->refresh()->headers))->toBeFalse();

    foreach ([$stored['secret'], $stored['headers'], 'v1'.substr($stored['payload'], 2), explode(':', $stored['payload'])[3]] as $movedValue) {
        DB::table('webhook_deliveries')->update(['payload' => $movedValue]);
        expect($isReadable(fn () => WebhookDelivery::query()->sole()->payload))->toBeFalse();
    }

    DB::table('webhook_deliveries')->update(['payload' => $stored['payload']]);
    expect($isReadable(fn () => WebhookDelivery::query()->sole()->payload))->toBeTrue();
})->with(['legacy refused' => false, 'legacy accepted' => true]);

it('refuses rows in a legacy format until the upgrade switch lets outbound:reencrypt rewrite them in place', function (): void {
    encryptedOutboundRows();
    reopenLegacyConversion();
    storeUnboundRows($this->oldKey);
    DB::table('webhook_deliveries')->update(['payload' => (new Encrypter($this->oldKey, 'aes-256-cbc'))->encryptString('{"type":"invoice.paid"}')]);
    $before = storedCiphertexts();
    $refusal = 'use a legacy encryption format, refused while outbound.encryption.should_accept_legacy is off; they were left unchanged. See UPGRADING.md#encrypted-columns.';

    expect(fn () => WebhookEndpoint::query()->sole()->headers)->toThrow(DecryptException::class, 'outbound.encryption.should_accept_legacy')
        ->and(fn () => WebhookEndpointSecret::query()->sole()->secret)->toThrow(DecryptException::class, 'outbound.encryption.should_accept_legacy')
        ->and(fn () => WebhookDelivery::query()->sole()->payload)->toThrow(DecryptException::class, 'outbound.encryption.should_accept_legacy');

    $this->artisan('outbound:reencrypt')
        ->expectsOutput('Re-encrypted 0 rows of webhook_endpoint_secrets.secret.')
        ->expectsOutput("1 rows of webhook_endpoint_secrets.secret {$refusal}")
        ->expectsOutput("1 rows of webhook_endpoints.headers {$refusal}")
        ->expectsOutput("1 rows of webhook_deliveries.payload {$refusal}")
        ->doesntExpectOutputToContain('could not be decrypted')
        ->assertFailed();
    expect(storedCiphertexts())->toBe($before);

    config(['outbound.encryption.should_accept_legacy' => true]);
    expectDecryptedRows();
    $this->artisan('outbound:reencrypt')
        ->expectsOutput('Re-encrypted 1 rows of webhook_endpoint_secrets.secret.')
        ->expectsOutput('Re-encrypted 1 rows of webhook_endpoints.headers.')
        ->expectsOutput('Re-encrypted 1 rows of webhook_deliveries.payload.')
        ->assertSuccessful();

    config(['outbound.encryption.should_accept_legacy' => false]);
    expectDecryptedRows();
    $this->artisan('outbound:reencrypt')->expectsOutput('Re-encrypted 0 rows of webhook_deliveries.payload.')->assertSuccessful();
});

it('keeps rewriting after a refused legacy row, a mismatched body and an unreadable row', function (): void {
    ['endpoint' => $endpoint, 'delivery' => $refused] = encryptedOutboundRows();
    $deliveryOf = function (string $eventId) use ($endpoint): WebhookDelivery {
        $delivery = $endpoint->deliveries()->make()->usePayload('{"type":"invoice.paid"}')->forceFill([
            'event_id' => $eventId, 'event_type' => 'invoice.paid', 'occurred_at' => now(), 'payload_version' => '1',
            'max_attempts' => 10, 'payload_expires_at' => now()->addDay(),
        ]);
        $delivery->save();

        return $delivery;
    };
    $mismatched = $deliveryOf('msg_2');
    $unknownDigest = $deliveryOf('msg_3');
    $corrupted = $deliveryOf('msg_5');
    $stale = $deliveryOf('msg_4');
    DB::table('webhook_deliveries')->where('id', $refused->id)->update(['payload' => unboundEnvelope($this->oldKey, '{"type":"invoice.paid"}')]);
    DB::table('webhook_deliveries')->where('id', $mismatched->id)->update(['payload_hash' => 'sha256:'.hash('sha256', 'another body')]);
    DB::table('webhook_deliveries')->where('id', $unknownDigest->id)->update(['payload_hash' => 'unknown:digest']);
    DB::table('webhook_deliveries')->where('id', $corrupted->id)->update(['payload' => 'v2:corrupted']);
    useEncryptionKeys($this->newKey, [$this->oldKey]);

    $this->artisan('outbound:reencrypt')
        ->expectsOutput('Re-encrypted 1 rows of webhook_deliveries.payload.')
        ->expectsOutputToContain('1 rows of webhook_deliveries.payload could not be decrypted')
        ->expectsOutput('2 rows of webhook_deliveries.payload do not match their payload_hash; they were left unchanged and are never sent.')
        ->expectsOutputToContain('1 rows of webhook_deliveries.payload use a legacy encryption format')
        ->assertFailed();

    expect(VersionedEncryptedCast::isCurrent((string) DB::table('webhook_deliveries')->where('id', $stale->id)->value('payload')))->toBeTrue()
        ->and(VersionedEncryptedCast::isCurrent((string) DB::table('webhook_deliveries')->where('id', $mismatched->id)->value('payload')))->toBeFalse();
});

it('fails the re-encryption on a legacy body that is not the one its row was stored with', function (): void {
    encryptedOutboundRows();
    reopenLegacyConversion();
    config(['outbound.encryption.should_accept_legacy' => true]);
    DB::table('webhook_deliveries')->update(['payload' => $moved = unboundEnvelope($this->oldKey, 'another value')]);

    $this->artisan('outbound:reencrypt')
        ->expectsOutput('Re-encrypted 0 rows of webhook_deliveries.payload.')
        ->expectsOutput('1 rows of webhook_deliveries.payload do not match their payload_hash; they were left unchanged and are never sent.')
        ->assertFailed();
    expect(storedCiphertexts()['payload'])->toBe($moved);
});

it('reads a row whatever letter case its public id comes back in', function (): void {
    $publicId = '019AB0C4-9F3E-7D11-8A2B-3C4D5E6F7A8B';
    $endpoint = (new WebhookEndpoint)->forceFill(['public_id' => $publicId, 'url' => 'https://hooks.example.com', 'headers' => ['a' => 'b']]);
    $endpoint->setRawAttributes([...$endpoint->getAttributes(), 'public_id' => strtolower($publicId)]);

    expect($endpoint->headers)->toBe(['a' => 'b']);
});

it('keeps the encrypted columns readable whenever the public id is set', function (): void {
    $publicId = '019ab0c4-9f3e-7d11-8a2b-3c4d5e6f7a8b';
    $endpoint = (new WebhookEndpoint)->forceFill(['headers' => ['a' => 'b'], 'url' => 'https://hooks.example.com', 'public_id' => $publicId]);
    $endpoint->save();
    $created = WebhookEndpoint::query()->create(['url' => 'https://hooks.example.com', 'headers' => ['c' => 'd']]);

    expect(WebhookEndpoint::query()->where('public_id', $publicId)->sole()->headers)->toBe(['a' => 'b'])
        ->and(WebhookEndpoint::query()->findOrFail($created->id)->headers)->toBe(['c' => 'd']);

    $withoutHeaders = (new WebhookEndpoint)->forceFill(['url' => 'https://hooks.example.com']);
    expect($withoutHeaders->forceFill(['is_active' => true])->public_id)->toBeNull();

    // The same id again leaves the ciphertext alone.
    $ciphertext = $endpoint->getAttributes()['headers'];
    $endpoint->public_id = $publicId;
    expect($endpoint->getAttributes()['headers'])->toBe($ciphertext)
        ->and($endpoint->setAttribute('public_id', $publicId))->toBe($endpoint);
});

it('encrypts a replicated row for its own public id', function (): void {
    ['endpoint' => $endpoint] = encryptedOutboundRows();
    $copy = $endpoint->replicate();
    $copy->save();
    $copyWithoutHeaders = $endpoint->replicate(['headers']);

    expect($copy->public_id)->not->toBe($endpoint->public_id)
        ->and(WebhookEndpoint::query()->findOrFail($copy->id)->headers)->toBe(['Authorization' => 'Bearer TOKEN123'])
        ->and($copyWithoutHeaders->getAttributes())->not->toHaveKey('headers');

    WebhookEndpoint::replicating(function (WebhookEndpoint $replica): void {
        $replica->headers = ['Authorization' => 'Bearer REPLACED'];
    });
    expect($endpoint->replicate()->headers)->toBe(['Authorization' => 'Bearer REPLACED'])
        ->and(WebhookEndpoint::query()->select(['id', 'public_id', 'url'])->findOrFail($endpoint->id)->replicate()->headers)->toBe(['Authorization' => 'Bearer REPLACED']);
});

it('stores and reads an empty encrypted column as null', function (): void {
    $endpoint = (new WebhookEndpoint)->forceFill(['url' => 'https://hooks.example.com', 'headers' => ['a' => 'b']]);
    $endpoint->headers = null;
    $endpoint->save();

    expect(DB::table('webhook_endpoints')->value('headers'))->toBeNull()
        ->and($endpoint->refresh()->headers)->toBeNull();
});

it('recognises only the two formats that are not tied to their row as legacy', function (string $stored, bool $isLegacy): void {
    expect(VersionedEncryptedCast::isLegacy($stored))->toBe($isLegacy);
})->with([['eyJpdiI6', true], ['v1:aes-256-cbc:id:payload', true], ['v2:aes-256-cbc:id:payload', false], ['v10:aes-256-cbc:id:payload', false]]);

it('needs the public id to read or write an encrypted column of a stored row', function (): void {
    encryptedOutboundRows();
    $endpoint = WebhookEndpoint::query()->select(['id', 'headers'])->sole();
    $secret = WebhookEndpointSecret::query()->select(['id', 'public_id', 'secret'])->sole();
    $message = 'Reading or writing webhook_endpoints.headers needs the public_id of its row.';

    expect(fn () => $endpoint->headers)->toThrow(DecryptException::class, $message)
        ->and(fn () => $endpoint->headers = ['a' => 'b'])->toThrow(DecryptException::class, $message)
        ->and(fn () => VersionedEncryptedCast::rowContext('webhook_endpoints', 'headers', ['public_id' => '']))->toThrow(DecryptException::class, $message)
        ->and(fn () => $secret->secret)->toThrow(DecryptException::class, 'Reading or writing webhook_endpoint_secrets.secret needs the endpoint_id of its row.')
        ->and(fn () => $secret->secret = 'whsec_x')->toThrow(DecryptException::class, 'needs the endpoint_id of its row.');
});

it('keeps a body readable when its endpoint is set or changed after it', function (): void {
    ['endpoint' => $endpoint, 'delivery' => $delivery] = encryptedOutboundRows();
    $secondEndpoint = $endpoint->replicate();
    $secondEndpoint->save();
    $unsaved = (new WebhookDelivery)->usePayload('{"late":true}');
    expect($unsaved->payload)->toBe('{"late":true}');

    $unsaved->endpoint()->associate($endpoint);
    $unsaved->forceFill([
        'event_id' => 'msg_late', 'event_type' => 'a', 'occurred_at' => now(), 'payload_version' => '1',
        'max_attempts' => 1, 'payload_expires_at' => now(),
    ])->save();
    $delivery->forceFill(['endpoint_id' => $secondEndpoint->id])->save();

    expect($unsaved->refresh()->payload)->toBe('{"late":true}')
        ->and($delivery->refresh()->payload)->toBe('{"type":"invoice.paid"}');

    DB::table('webhook_deliveries')->where('id', $delivery->id)->update(['endpoint_id' => $endpoint->id]);
    expect(fn () => $delivery->refresh()->payload)->toThrow(DecryptException::class);
});

it('leaves a legacy secret or header value its column cannot hold unchanged', function (string $table, string $column, string $plaintext, ?string $reason): void {
    encryptedOutboundRows();
    reopenLegacyConversion();
    config(['outbound.encryption.should_accept_legacy' => true]);
    DB::table($table)->update([$column => $stored = unboundEnvelope($this->oldKey, $plaintext)]);

    if ($reason === null) {
        $this->artisan('outbound:reencrypt')->expectsOutput("Re-encrypted 1 rows of {$table}.{$column}.")->assertSuccessful();

        return;
    }

    $this->artisan('outbound:reencrypt')
        ->expectsOutput("Re-encrypted 0 rows of {$table}.{$column}.")
        ->expectsOutput("1 rows of {$table}.{$column} {$reason}; they were left unchanged and are never sent.")
        ->assertFailed();
    expect(storedCiphertexts()[$column])->toBe($stored);
})->with([
    ['webhook_endpoint_secrets', 'secret', 'application value', 'do not hold a whsec_ secret'],
    ['webhook_endpoints', 'headers', 'application value', 'do not hold a map of header names to strings'],
    ['webhook_endpoints', 'headers', '"text"', 'do not hold a map of header names to strings'],
    ['webhook_endpoints', 'headers', '{"a":"b","c":{"d":"e"}}', 'do not hold a map of header names to strings'],
    ['webhook_endpoints', 'headers', '["a"]', 'do not hold a map of header names to strings'],
    ['webhook_endpoints', 'headers', '[]', null],
]);

it('does not check a secret in the current envelope again', function (): void {
    ['secret' => $secret] = encryptedOutboundRows();
    $secret->forceFill(['secret' => 'not a whsec_ value'])->save();

    $this->artisan('outbound:reencrypt')->assertSuccessful();
});

it('does not overwrite or count a row another process wrote after it was read', function (): void {
    encryptedOutboundRows();
    useEncryptionKeys($this->newKey, [$this->oldKey]);
    $hasWritten = false;
    DB::connection()->beforeExecuting(function (string $statement) use (&$hasWritten): void {
        if (! $hasWritten && preg_match('/^update .webhook_endpoints/', $statement) === 1) {
            $hasWritten = true;
            WebhookEndpoint::query()->sole()->forceFill(['headers' => ['written' => 'meanwhile']])->save();
        }
    });

    $this->artisan('outbound:reencrypt')->expectsOutput('Re-encrypted 0 rows of webhook_endpoints.headers.')->assertSuccessful();
    expect(WebhookEndpoint::query()->sole()->headers)->toBe(['written' => 'meanwhile']);
});

it('verifies a body against tagged and legacy digests, and refuses an unknown algorithm', function (): void {
    $delivery = (new WebhookDelivery)->usePayload('{"type":"invoice.paid"}');

    expect($delivery->payload_hash)->toBe('sha256:'.hash('sha256', '{"type":"invoice.paid"}'))
        ->and($delivery->payloadMatches('{"type":"invoice.paid"}'))->toBeTrue()
        ->and($delivery->payloadMatches('{"type":"invoice.void"}'))->toBeFalse();

    $delivery->forceFill(['payload_hash' => hash('sha256', '{"type":"invoice.paid"}')]);
    expect($delivery->payloadMatches('{"type":"invoice.paid"}'))->toBeTrue();

    $delivery->forceFill(['payload_hash' => null]);
    expect($delivery->payloadMatches('{"type":"invoice.paid"}'))->toBeFalse();

    $delivery->forceFill(['payload_hash' => 'sha3-256:'.hash('sha3-256', '{"type":"invoice.paid"}')]);
    expect(fn () => $delivery->payloadMatches('{"type":"invoice.paid"}'))
        ->toThrow(UnexpectedValueException::class, 'Unknown payload digest algorithm.');
});

it('refuses a legacy row stored after the conversion completed, whatever the switch says', function (bool $isSwitchOn): void {
    encryptedOutboundRows();
    reopenLegacyConversion();
    storeUnboundRows($this->oldKey);
    config(['outbound.encryption.should_accept_legacy' => true]);

    $this->artisan('outbound:reencrypt')
        ->expectsOutput('The legacy conversion is complete and recorded: legacy rows are refused from now on.')
        ->doesntExpectOutputToContain('should_accept_legacy: ')
        ->assertSuccessful();
    expect(config('outbound.encryption.should_accept_legacy'))->toBeTrue()
        ->and(DB::table('webhook_encryption_conversions')->sole()->format)->toBe('v2');
    expectDecryptedRows();

    storeUnboundRows($this->oldKey);
    $planted = storedCiphertexts();
    config(['outbound.encryption.should_accept_legacy' => $isSwitchOn]);

    foreach ([['--dry-run' => true], []] as $options) {
        $this->artisan('outbound:reencrypt', $options)
            ->expectsOutput('1 rows of webhook_endpoint_secrets.secret use a legacy encryption format, refused because this database already completed its conversion; they were left unchanged. See UPGRADING.md#encrypted-columns.')
            ->expectsOutputToContain('1 rows of webhook_endpoints.headers use a legacy')
            ->expectsOutputToContain('1 rows of webhook_deliveries.payload use a legacy')
            ->doesntExpectOutputToContain('could not be decrypted')
            ->assertFailed();
    }

    expect(storedCiphertexts())->toBe($planted)
        ->and(fn () => WebhookEndpointSecret::query()->sole()->secret)->toThrow(DecryptException::class, $isSwitchOn ? 'completed its conversion' : 'should_accept_legacy');
})->with(['switch on' => true, 'switch off' => false]);

it('rolls back every converted row and the record when a row or the deploy check fails', function (string $failure): void {
    encryptedOutboundRows();
    reopenLegacyConversion();
    storeUnboundRows($this->oldKey);
    $stored = storedCiphertexts();
    config(['outbound.encryption.should_accept_legacy' => true]);
    $transactionLevel = DB::transactionLevel();

    if ($failure === 'row') {
        DB::table('webhook_deliveries')->update(['payload' => $stored['payload'] = 'unreadable']);
    } else {
        config(['outbound.webhooks.scope_column' => 'missing_scope']);
    }

    $this->artisan('outbound:reencrypt')
        ->expectsOutput('Re-encrypted 1 rows of webhook_endpoint_secrets.secret.')
        ->expectsOutput('The legacy conversion did not complete, so every change of this run was rolled back. Fix the problems above and run outbound:reencrypt again.')
        ->doesntExpectOutputToContain('complete and recorded')
        ->assertFailed();

    expect(storedCiphertexts())->toBe($stored)
        ->and(DB::table('webhook_encryption_conversions')->exists())->toBeFalse()
        ->and(DB::transactionLevel())->toBe($transactionLevel)
        ->and(config('outbound.encryption.should_accept_legacy'))->toBeTrue();
})->with(['row', 'deploy check']);

it('does not record a dry run, and undoes the conversion with the transaction of its caller', function (): void {
    encryptedOutboundRows();
    reopenLegacyConversion();
    storeUnboundRows($this->oldKey);
    $stored = storedCiphertexts();
    config(['outbound.encryption.should_accept_legacy' => true]);

    $this->artisan('outbound:reencrypt', ['--dry-run' => true])
        ->expectsOutput('Would re-encrypt 1 rows of webhook_endpoint_secrets.secret.')
        ->assertSuccessful();
    expect(DB::table('webhook_encryption_conversions')->exists())->toBeFalse();

    DB::beginTransaction();
    $this->artisan('outbound:reencrypt')->assertSuccessful();
    expect(DB::table('webhook_encryption_conversions')->exists())->toBeTrue();
    DB::rollBack();

    expect(DB::table('webhook_encryption_conversions')->exists())->toBeFalse()
        ->and(storedCiphertexts())->toBe($stored);
});

it('refuses legacy rows when a parallel run records the conversion first', function (): void {
    encryptedOutboundRows();
    reopenLegacyConversion();
    storeUnboundRows($this->oldKey);
    $stored = storedCiphertexts();
    config(['outbound.encryption.should_accept_legacy' => true]);
    $hasRecorded = false;
    DB::connection()->beforeExecuting(function (string $statement) use (&$hasRecorded): void {
        if (! $hasRecorded && preg_match('/^insert .*webhook_encryption_conversions/', $statement) === 1) {
            $hasRecorded = true;
            DB::table('webhook_encryption_conversions')->insert(['format' => 'v2', 'completed_at' => now()]);
        }
    });

    $this->artisan('outbound:reencrypt')
        ->expectsOutputToContain('refused because this database already completed its conversion')
        ->assertFailed();
    expect($hasRecorded)->toBeTrue()->and(storedCiphertexts())->toBe($stored);
});

it('keeps its own rewrites when a parallel run records the conversion first', function (): void {
    encryptedOutboundRows();
    reopenLegacyConversion();
    useEncryptionKeys($this->newKey, [$this->oldKey]);
    $transactionLevel = DB::transactionLevel();
    $hasRecorded = false;
    DB::connection()->beforeExecuting(function (string $statement) use (&$hasRecorded): void {
        if (! $hasRecorded && preg_match('/^insert .*webhook_encryption_conversions/', $statement) === 1) {
            $hasRecorded = true;
            DB::table('webhook_encryption_conversions')->insert(['format' => 'v2', 'completed_at' => now()]);
        }
    });

    $this->artisan('outbound:reencrypt')
        ->expectsOutput('Re-encrypted 1 rows of webhook_endpoint_secrets.secret.')
        ->doesntExpectOutputToContain('complete and recorded')
        ->assertSuccessful();
    expect($hasRecorded)->toBeTrue()
        ->and(VersionedEncryptedCast::isCurrent(storedCiphertexts()['secret']))->toBeTrue()
        ->and(DB::transactionLevel())->toBe($transactionLevel);
});

it('keeps the rows a key rotation could rewrite once the conversion is recorded, even if another row fails', function (): void {
    encryptedOutboundRows();
    DB::table('webhook_deliveries')->update(['payload' => 'v2:corrupted']);
    useEncryptionKeys($this->newKey, [$this->oldKey]);

    $this->artisan('outbound:reencrypt')->doesntExpectOutputToContain('rolled back')->assertFailed();
    expect(VersionedEncryptedCast::isCurrent(storedCiphertexts()['secret']))->toBeTrue();
});

it('records the conversion in the migration only when there is nothing to convert, and keeps it on rollback', function (): void {
    $migration = require __DIR__.'/../../../../database/migrations/2026_12_26_000001_create_webhook_encryption_conversions_table.php';
    $isRecorded = static fn (): bool => DB::table('webhook_encryption_conversions')->where('format', VersionedEncryptedCast::FORMAT_VERSION)->exists();
    expect($isRecorded())->toBeTrue();

    encryptedOutboundRows();
    $current = storedCiphertexts();
    reopenLegacyConversion();
    $migration->up();
    expect($isRecorded())->toBeTrue();

    storeUnboundRows($this->oldKey);
    $legacy = storedCiphertexts();
    $migration->down();
    $migration->up();
    expect($isRecorded())->toBeTrue();

    foreach (['headers' => 'webhook_endpoints', 'secret' => 'webhook_endpoint_secrets', 'payload' => 'webhook_deliveries'] as $legacyColumn => $legacyTable) {
        foreach (['headers' => 'webhook_endpoints', 'secret' => 'webhook_endpoint_secrets', 'payload' => 'webhook_deliveries'] as $column => $table) {
            DB::table($table)->update([$column => ($column === $legacyColumn ? $legacy : $current)[$column]]);
        }

        reopenLegacyConversion();
        $migration->up();
        expect($isRecorded())->toBeFalse();
    }
});

it('refuses legacy rows and does not run while the record table is missing', function (): void {
    config(['outbound.encryption.should_accept_legacy' => true]);
    config()->set('database.connections.outbound_unmigrated', ['driver' => 'sqlite', 'database' => ':memory:']);

    try {
        expect(fn () => VersionedEncryptedCast::decrypt(unboundEnvelope($this->oldKey, 'x'), 'row', DB::connection('outbound_unmigrated')))
            ->toThrow(DecryptException::class, 'has not run the package migrations');

        DB::usingConnection('outbound_unmigrated', fn () => $this->artisan('outbound:reencrypt')
            ->expectsOutput('database: table webhook_encryption_conversions is missing (run the migrations).')
            ->doesntExpectOutputToContain('Re-encrypted')
            ->assertFailed()
            ->run());
    } finally {
        DB::purge('outbound_unmigrated');
    }
});

it('refuses a legacy value when the caller does not say which database it came from', function (): void {
    reopenLegacyConversion();
    config(['outbound.encryption.should_accept_legacy' => true]);
    $stored = unboundEnvelope($this->oldKey, 'x');

    expect(fn () => VersionedEncryptedCast::decrypt($stored, 'row'))->toThrow(DecryptException::class, 'completed its conversion')
        ->and(VersionedEncryptedCast::decrypt($stored, 'row', DB::connection()))->toBe('x');
});

it('decides by the record in the database a row was read from, not the default one', function (bool $isDefaultOpen): void {
    encryptedOutboundRows();
    config(['outbound.encryption.should_accept_legacy' => true]);
    config()->set('database.connections.outbound_other', ['driver' => 'sqlite', 'database' => ':memory:']);

    try {
        DB::usingConnection('outbound_other', function (): void {
            foreach (glob(__DIR__.'/../../../../database/migrations/*.php') ?: [] as $migrationPath) {
                (require $migrationPath)->up();
            }

            encryptedOutboundRows();
        });

        foreach (['outbound_other' => ! $isDefaultOpen, DB::getDefaultConnection() => $isDefaultOpen] as $connectionName => $isOpen) {
            DB::usingConnection($connectionName, function () use ($isOpen): void {
                storeUnboundRows($this->oldKey);
                $isOpen && reopenLegacyConversion();
            });
        }

        $other = WebhookEndpoint::on('outbound_other')->sole();
        $read = [
            [fn () => WebhookEndpoint::query()->sole()->headers, $isDefaultOpen],
            [fn () => $other->headers, ! $isDefaultOpen],
            [fn () => $other->secrets()->sole()->secret, ! $isDefaultOpen],
            [fn () => $other->deliveries()->sole()->payload, ! $isDefaultOpen],
        ];

        foreach ($read as [$readValue, $isReadable]) {
            $isReadable ? expect($readValue())->not->toBeEmpty() : expect($readValue)->toThrow(DecryptException::class, 'completed its conversion');
        }

        DB::usingConnection('outbound_other', fn () => $this->artisan('outbound:check')
            ->{$isDefaultOpen ? 'expectsOutputToContain' : 'doesntExpectOutputToContain'}('should_accept_legacy: has no effect')
            ->run());
    } finally {
        DB::purge('outbound_other');
    }
})->with(['default open, other closed' => true, 'default closed, other open' => false]);

/**
 * Two sessions of one SQLite database in WAL mode with the package tables. A
 * lock that is not free fails at once.
 *
 * @param  Closure(Connection $reader, Connection $writer): void  $test
 */
function withSqliteWalSessions(Closure $test): void
{
    $databasePath = (string) tempnam(sys_get_temp_dir(), 'outbound-wal-');
    $configuration = ['driver' => 'sqlite', 'database' => $databasePath, 'prefix' => 'app_', 'busy_timeout' => 0, 'journal_mode' => 'wal'];
    config()->set('database.connections.outbound_reader', $configuration);
    config()->set('database.connections.outbound_writer', $configuration);

    try {
        DB::usingConnection('outbound_writer', function (): void {
            foreach (glob(__DIR__.'/../../../../database/migrations/*.php') ?: [] as $migrationPath) {
                (require $migrationPath)->up();
            }

            reopenLegacyConversion();
        });
        $test(DB::connection('outbound_reader'), DB::connection('outbound_writer'));
    } finally {
        DB::purge('outbound_reader');
        DB::purge('outbound_writer');
        array_map(unlink(...), glob($databasePath.'*') ?: []);
    }
}

it('refuses a legacy value while an SQLite session still reads a snapshot older than the record', function (string $snapshotHolder): void {
    config(['outbound.encryption.should_accept_legacy' => true]);
    $stored = unboundEnvelope($this->oldKey, 'x');

    withSqliteWalSessions(function (Connection $reader, Connection $writer) use ($stored, $snapshotHolder): void {
        if ($snapshotHolder === 'transaction') {
            $reader->beginTransaction();
        } else {
            $openCursor = $reader->cursor('select name from sqlite_master');
            $openCursor->current();
        }

        expect(VersionedEncryptedCast::decrypt($stored, 'row', $reader))->toBe('x');
        $writer->table('webhook_encryption_conversions')->insert(['format' => 'v2', 'completed_at' => now()]);

        expect($reader->table('webhook_encryption_conversions')->exists())->toBeFalse()
            ->and(fn () => VersionedEncryptedCast::decrypt($stored, 'row', $reader))->toThrow(DecryptException::class, 'completed its conversion');
    });
})->with(['transaction', 'open cursor']);

it('refuses a legacy value when no new SQLite session can be opened', function (): void {
    config(['outbound.encryption.should_accept_legacy' => true]);
    $stored = unboundEnvelope($this->oldKey, 'x');

    withSqliteWalSessions(function (Connection $reader) use ($stored): void {
        $databasePath = (string) $reader->getConfig('database');
        expect($reader->table('webhook_encryption_conversions')->exists())->toBeFalse();
        rename($databasePath, $databasePath.'-moved');

        expect(fn () => VersionedEncryptedCast::decrypt($stored, 'row', $reader))->toThrow(DecryptException::class, 'completed its conversion')
            // A session that may write would have created an empty database here.
            ->and(file_exists($databasePath))->toBeFalse();
    });
});

it('asks the write connection about the record when SQLite reads and writes use different files', function (string $readJournalMode): void {
    config(['outbound.encryption.should_accept_legacy' => true]);
    $stored = unboundEnvelope($this->oldKey, 'x');

    withSqliteWalSessions(function (Connection $reader, Connection $writer) use ($stored, $readJournalMode): void {
        $writePath = (string) $writer->getConfig('database');
        $readPath = $writePath.'-read';
        touch($readPath);
        config()->set('database.connections.outbound_split', [
            'driver' => 'sqlite', 'prefix' => 'app_', 'busy_timeout' => 0,
            'read' => ['database' => $readPath, 'journal_mode' => $readJournalMode],
            'write' => ['database' => $writePath, 'journal_mode' => 'wal'],
        ]);
        $split = DB::connection('outbound_split');

        try {
            // The file for reads has the table and will never have the record.
            $split->getReadPdo()->exec('create table app_webhook_encryption_conversions (format varchar primary key, completed_at datetime)');
            expect($split->scalar('pragma journal_mode'))->toBe($readJournalMode)
                ->and($split->scalar('pragma journal_mode', useReadPdo: false))->toBe('wal');

            // An unfinished read keeps the write connection on its snapshot, without a transaction that would route every read there.
            $openRead = $split->getPdo()->query('select name from sqlite_master');
            $openRead->fetch();
            expect(VersionedEncryptedCast::decrypt($stored, 'row', $split))->toBe('x');

            $writer->table('webhook_encryption_conversions')->insert(['format' => 'v2', 'completed_at' => now()]);
            expect($split->table('webhook_encryption_conversions')->useWritePdo()->exists())->toBeFalse()
                ->and(fn () => VersionedEncryptedCast::decrypt($stored, 'row', $split))->toThrow(DecryptException::class, 'completed its conversion');
        } finally {
            $openRead = null;
            DB::purge('outbound_split');
        }
    });
})->with(['other journal mode' => 'delete', 'other file' => 'wal']);

it('exports legacy bodies without a write or a write lock on SQLite, up to the conversion', function (): void {
    config(['outbound.encryption.should_accept_legacy' => true]);
    $personId = '019ab0c4-9f3e-7d11-8a2b-3c4d5e6f7a8b';

    withSqliteWalSessions(function (Connection $reader, Connection $writer) use ($personId): void {
        DB::usingConnection('outbound_writer', function () use ($personId): void {
            $delivery = encryptedOutboundRows()['delivery']->forceFill(['subject_public_id' => $personId]);
            $delivery->save();
            $delivery->replicate()->forceFill(['public_id' => '019ab0c4-9f3e-7d11-8a2b-3c4d5e6f7a8c', 'event_id' => 'msg_2'])->save();
            storeUnboundRows($this->oldKey);
        });
        $writer->statement('create table unrelated (id integer)');
        // SQLite itself refuses any write of the export.
        $reader->statement('pragma query_only = on');
        $reader->beginTransaction();

        DB::usingConnection('outbound_reader', function () use ($personId, $writer): void {
            $rows = app(OutboundExporter::class)->stream('1', $personId)['webhook_deliveries']['rows'];
            expect($rows->current()['payload'])->toBe('{"type":"invoice.paid"}');

            // The export and its transaction are still open.
            $writer->insert('insert into unrelated values (1)');
            $writer->table('webhook_encryption_conversions')->insert(['format' => 'v2', 'completed_at' => now()]);

            expect(fn () => $rows->next())->toThrow(RuntimeException::class, 'Outbound export could not decrypt a delivery payload.');
        });
    });
});

it('reads the record of a server database outside the snapshot, or refuses', function (string $driver, ?string $isolationLevel, bool $isRecorded, bool $isAccepted): void {
    config(['outbound.encryption.should_accept_legacy' => true]);
    $connection = Mockery::mock(($driver === 'pgsql' ? PostgresConnection::class : MySqlConnection::class).'[getSchemaBuilder,scalar,select]', [static fn () => null, '', '', ['driver' => $driver]]);
    $connection->shouldReceive('getSchemaBuilder->hasTable')->andReturnTrue();
    $connection->shouldReceive('scalar')->with('show transaction_isolation', [], false)->andReturn($isolationLevel);
    // The snapshot has no record; only the last read may see it.
    $connection->shouldReceive('select')->andReturnUsing(static fn (string $query): array => match (true) {
        str_contains($query, 'exists') => [['exists' => 0]],
        $driver === 'pgsql' ? ! str_contains($query, ' for ') : str_ends_with($query, 'lock in share mode') => $isRecorded ? [(object) ['format' => 'v2']] : [],
        default => throw new LogicException("Unexpected read: {$query}"),
    });
    $read = fn (): string => VersionedEncryptedCast::decrypt(unboundEnvelope($this->oldKey, 'x'), 'row', $connection);

    $isAccepted ? expect($read())->toBe('x') : expect($read)->toThrow(DecryptException::class, 'completed its conversion');
})->with([
    'mysql, recorded since' => ['mysql', null, true, false],
    'mysql, still open' => ['mysql', null, false, true],
    'postgres read committed, recorded since' => ['pgsql', 'read committed', true, false],
    'postgres read committed, still open' => ['pgsql', 'read committed', false, true],
    'postgres repeatable read' => ['pgsql', 'repeatable read', false, false],
]);
