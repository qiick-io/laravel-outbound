<?php

declare(strict_types=1);

namespace Qiick\Outbound\Crypto;

use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Encryption\Encrypter;
use InvalidArgumentException;
use JsonException;

/**
 * Eloquent cast that encrypts a column at rest in a self-describing envelope.
 *
 * Laravel's own `encrypted` cast stores a bare payload that names neither the
 * cipher nor the key, so a cipher change would need a table rewrite before the
 * old rows could be read. This cast stores `v1:<cipher>:<key id>:<payload>`:
 *
 * - `v1` is this envelope's format version; an unknown version fails closed.
 * - `<cipher>` is the Laravel cipher (`aes-256-cbc`, `aes-256-gcm`, …) the
 *   payload was written with, so changing `app.cipher` keeps old rows readable.
 * - `<key id>` is a one-way fingerprint of the `APP_KEY` that wrote the row,
 *   so `APP_PREVIOUS_KEYS` rotation reads it with exactly that key and
 *   `outbound:reencrypt` can tell which rows still need rewriting.
 * - `<payload>` is Laravel's base64 JSON payload (`iv`, `value`, `mac`, `tag`).
 *
 * A value without the envelope is a legacy bare Laravel payload (base64 never
 * contains `:`) and is read with the host encrypter: `app.cipher` with
 * `APP_KEY` and `APP_PREVIOUS_KEYS`. Every write uses the current envelope.
 *
 * @implements CastsAttributes<mixed, mixed>
 *
 * @internal
 */
final class VersionedEncryptedCast implements CastsAttributes
{
    public const string FORMAT_VERSION = 'v1';

    /**
     * @param  string|null  $type  `array` stores JSON like Laravel's `encrypted:array`
     */
    public function __construct(private readonly ?string $type = null) {}

    /**
     * @param  array<string, mixed>  $attributes
     *
     * @throws DecryptException when the envelope, key or payload is not readable
     */
    public function get(Model $model, string $key, mixed $value, array $attributes): mixed
    {
        if ($value === null) {
            return null;
        }

        $plaintext = self::decrypt(self::storedString($value));

        if ($this->type !== 'array') {
            return $plaintext;
        }

        try {
            return json_decode($plaintext, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new DecryptException('The decrypted value is not JSON.');
        }
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        if ($value === null) {
            return null;
        }

        if ($this->type === 'array') {
            return self::encrypt(json_encode($value, JSON_THROW_ON_ERROR));
        }

        if (! is_string($value)) {
            throw new InvalidArgumentException("The {$key} attribute must be a string.");
        }

        return self::encrypt($value);
    }

    /**
     * Encrypt with the current `APP_KEY` and `app.cipher` in the current envelope.
     */
    public static function encrypt(#[\SensitiveParameter] string $plaintext): string
    {
        $key = self::readableKeys()[0];
        $cipher = self::configuredCipher();

        return implode(':', [
            self::FORMAT_VERSION,
            $cipher,
            self::keyId($key),
            (new Encrypter($key, $cipher))->encryptString($plaintext),
        ]);
    }

    /**
     * Decrypt the current envelope or a legacy bare Laravel payload.
     *
     * @throws DecryptException on an unknown format version or cipher, a key id
     *                          no configured key matches, or a payload that does
     *                          not authenticate; the message carries no value
     */
    public static function decrypt(string $stored): string
    {
        if (! str_contains($stored, ':')) {
            return self::hostEncrypter()->decryptString($stored);
        }

        // Laravel's base64 payload has no `:`, so exactly four parts or nothing.
        $parts = explode(':', $stored);

        if (count($parts) !== 4 || $parts[0] !== self::FORMAT_VERSION) {
            throw new DecryptException('Unknown encrypted value format version.');
        }

        [, $cipher, $keyId, $payload] = $parts;

        foreach (self::readableKeys() as $candidateKey) {
            if (! hash_equals(self::keyId($candidateKey), $keyId)) {
                continue;
            }

            if (! Encrypter::supported($candidateKey, $cipher)) {
                throw new DecryptException('Unsupported cipher for the stored encrypted value.');
            }

            return (new Encrypter($candidateKey, $cipher))->decryptString($payload);
        }

        throw new DecryptException('No configured APP_KEY, APP_PREVIOUS_KEYS or OUTBOUND_PREVIOUS_KEYS entry matches the stored key id.');
    }

    /**
     * Whether a stored value is already in the current envelope, under the
     * current key and cipher, so re-encryption can skip it.
     */
    public static function isCurrent(string $stored): bool
    {
        return array_slice(explode(':', $stored), 0, 3) === [self::FORMAT_VERSION, self::configuredCipher(), self::keyId(self::readableKeys()[0])];
    }

    /**
     * APP_KEY first, then APP_PREVIOUS_KEYS and OUTBOUND_PREVIOUS_KEYS, parsed
     * from config rather than taken from Laravel's encrypter, which refuses a
     * previous key of another length than the current cipher needs.
     *
     * @return non-empty-list<string>
     *
     * @throws DecryptException when APP_KEY is not set
     */
    private static function readableKeys(): array
    {
        $currentKey = config('app.key');

        // Never fall back to a previous key for new ciphertext.
        if (! is_string($currentKey) || trim($currentKey) === '') {
            throw new DecryptException('APP_KEY is not set.');
        }

        $previousKeys = config('app.previous_keys', []);
        $outboundPreviousKeys = config('outbound.encryption.previous_keys');
        $configuredPreviousKeys = array_filter([
            ...(is_array($previousKeys) ? $previousKeys : []),
            ...(is_string($outboundPreviousKeys) ? explode(',', $outboundPreviousKeys) : []),
        ], is_string(...));

        // A blank entry becomes an empty key, whose id matches no stored row.
        return [
            self::parsedKey(trim($currentKey)),
            ...array_map(static fn (string $configuredKey): string => self::parsedKey(trim($configuredKey)), array_values($configuredPreviousKeys)),
        ];
    }

    /** The raw key bytes, read as Laravel reads `base64:` keys. */
    private static function parsedKey(#[\SensitiveParameter] string $configuredKey): string
    {
        return str_starts_with($configuredKey, 'base64:') ? base64_decode(substr($configuredKey, 7)) : $configuredKey;
    }

    /**
     * A short one-way fingerprint that names a key without revealing it.
     */
    private static function keyId(#[\SensitiveParameter] string $key): string
    {
        // Equivalent mutant: any 16-hex window of the HMAC is as good an id.
        return substr(hash_hmac('sha256', 'qiick-outbound-key-id', $key), 0, 16); // @pest-mutate-ignore: IncrementInteger
    }

    private static function configuredCipher(): string
    {
        $cipher = config('app.cipher', 'aes-256-cbc');

        return strtolower(is_string($cipher) ? $cipher : 'aes-256-cbc');
    }

    private static function hostEncrypter(): Encrypter
    {
        /** @var Encrypter */
        return app('encrypter');
    }

    private static function storedString(mixed $value): string
    {
        if (! is_string($value)) {
            throw new DecryptException('The encrypted value is not a string.');
        }

        return $value;
    }
}
