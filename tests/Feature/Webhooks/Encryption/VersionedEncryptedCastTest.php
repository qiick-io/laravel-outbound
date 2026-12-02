<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\DB;
use Qiick\Outbound\Crypto\VersionedEncryptedCast;
use Qiick\Outbound\Models\WebhookDelivery;
use Qiick\Outbound\Models\WebhookEndpoint;
use Qiick\Outbound\Models\WebhookEndpointSecret;

/*
 * Every encrypted column names its envelope version, cipher and key, so an
 * APP_KEY rotation or a cipher change reads old rows without a table rewrite,
 * a legacy bare Laravel payload keeps reading, and anything else fails closed.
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

it('writes every encrypted column in the v1 envelope naming cipher and key', function (): void {
    encryptedOutboundRows();

    foreach (storedCiphertexts() as $storedValue) {
        expect($storedValue)->toMatch('/^v1:aes-256-cbc:[0-9a-f]{16}:[A-Za-z0-9+\/=]+$/')
            ->and($storedValue)->not->toContain('TOKEN123')->not->toContain('whsec_')->not->toContain('invoice');
    }

    expectDecryptedRows();
});

it('reads legacy bare Laravel payloads side by side with the v1 envelope', function (): void {
    encryptedOutboundRows();
    $legacyEncrypter = new Encrypter($this->oldKey, 'aes-256-cbc');
    DB::table('webhook_endpoints')->update(['headers' => $legacyEncrypter->encryptString('{"Authorization":"Bearer TOKEN123"}')]);
    DB::table('webhook_deliveries')->update(['payload' => $legacyEncrypter->encryptString('{"type":"invoice.paid"}')]);

    expect(storedCiphertexts()['headers'])->not->toContain(':')
        ->and(storedCiphertexts()['secret'])->toStartWith('v1:');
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

    expect(VersionedEncryptedCast::encrypt('x'))->toStartWith('v1:aes-256-gcm:')
        ->and(VersionedEncryptedCast::decrypt(VersionedEncryptedCast::encrypt('x')))->toBe('x');
});

it('fails closed on an unknown envelope version, cipher or a tampered payload', function (string $storedValue): void {
    expect(fn () => VersionedEncryptedCast::decrypt($storedValue))->toThrow(DecryptException::class);
})->with([
    'unknown version' => fn () => 'v2'.substr(VersionedEncryptedCast::encrypt('secret'), 2),
    'unknown cipher' => fn () => str_replace(':aes-256-cbc:', ':rot13:', VersionedEncryptedCast::encrypt('secret')),
    'cipher downgraded to a shorter key' => fn () => str_replace(':aes-256-cbc:', ':aes-128-cbc:', VersionedEncryptedCast::encrypt('secret')),
    'missing payload' => fn () => 'v1:aes-256-cbc',
    'tampered payload' => fn () => substr(VersionedEncryptedCast::encrypt('secret'), 0, -4).'AAA=',
]);

it('re-encrypts legacy and previous-key rows with outbound:reencrypt, after a dry run that changes nothing', function (): void {
    encryptedOutboundRows();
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
    expect(storedCiphertexts()['secret'])->toStartWith('v1:aes-256-gcm:');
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
        expect($storedValue)->toStartWith('v1:aes-128-gcm:');
    }
});

it('reports a corrupt row in the current envelope instead of skipping it, in both modes', function (string $corruption): void {
    encryptedOutboundRows();
    $stored = storedCiphertexts()['secret'];
    $corrupted = match ($corruption) {
        'tampered payload' => substr($stored, 0, -8).'AAAAAAA=',
        'key id with a suffix' => preg_replace('/^(v1:aes-256-cbc:[0-9a-f]{16})/', '$1f', $stored),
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
    $stored = VersionedEncryptedCast::encrypt('x');
    config(['app.key' => $appKey, 'app.previous_keys' => ['base64:'.base64_encode($this->oldKey)]]);

    expect(fn () => VersionedEncryptedCast::encrypt('x'))->toThrow(DecryptException::class, 'APP_KEY is not set.')
        ->and(fn () => VersionedEncryptedCast::decrypt($stored))->toThrow(DecryptException::class, 'APP_KEY is not set.');
})->with(['missing' => null, 'blank' => '   ', 'empty' => '']);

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
