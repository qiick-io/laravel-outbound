<?php

declare(strict_types=1);

namespace Qiick\Outbound\Crypto;

use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\SQLiteConnection;
use Illuminate\Encryption\Encrypter;
use InvalidArgumentException;
use JsonException;
use Pdo\Sqlite;
use PDOException;
use SensitiveParameterValue;

/**
 * Eloquent cast that encrypts a column at rest in a self-describing envelope.
 *
 * Laravel's own `encrypted` cast stores a bare payload that names neither the
 * cipher nor the key, so a cipher change would need a table rewrite before the
 * old rows could be read. This cast stores `v2:<cipher>:<key id>:<payload>`:
 *
 * - `v2` is this envelope's format version; an unknown version fails closed.
 * - `<cipher>` is the Laravel cipher (`aes-256-cbc`, `aes-256-gcm`, …) the
 *   payload was written with, so changing `app.cipher` keeps old rows readable.
 * - `<key id>` is a one-way fingerprint of the `APP_KEY` that wrote the row,
 *   so `APP_PREVIOUS_KEYS` rotation reads it with exactly that key and
 *   `outbound:reencrypt` can tell which rows still need rewriting.
 * - `<payload>` is Laravel's base64 JSON payload (`iv`, `value`, `mac`, `tag`),
 *   under a key derived from the `APP_KEY` for this table, column, `public_id`
 *   and, for a secret or a delivery, owning endpoint: it decrypts only in the
 *   place it was written for.
 *
 * Two legacy formats are encrypted with the plain `APP_KEY`, like every other
 * value the application encrypts, so nothing proves they belong to the row:
 * `v1`, the same envelope without the derived key, and a bare Laravel payload
 * (base64 never contains `:`), read with the host encrypter. Both are refused
 * unless `outbound.encryption.should_accept_legacy` is on, for the time an upgrade
 * needs to run `outbound:reencrypt`, and for good once that conversion is
 * recorded in the database. Every write uses the current envelope.
 *
 * @implements CastsAttributes<mixed, mixed>
 *
 * @internal
 */
final class VersionedEncryptedCast implements CastsAttributes
{
    /**
     * A wrapped input must never become Eloquent's cached attribute value.
     * String and array results already bypass Eloquent's object cache.
     */
    public bool $withoutObjectCaching = true;

    public const string FORMAT_VERSION = 'v2';

    /** Holds a row for {@see FORMAT_VERSION} once no legacy value is accepted any more. */
    public const string CONVERSIONS_TABLE = 'webhook_encryption_conversions';

    private const string UNBOUND_FORMAT_VERSION = 'v1';

    /**
     * @param  string|null  $type  `array` stores JSON like Laravel's `encrypted:array`
     */
    public function __construct(private readonly ?string $type = null) {}

    /**
     * @param  array<string, mixed>  $attributes
     *
     * @throws DecryptException when the envelope, key or payload is not readable,
     *                          or the model was loaded without its {@see contextColumns()}
     */
    public function get(Model $model, string $key, #[\SensitiveParameter] mixed $value, #[\SensitiveParameter] array $attributes): mixed
    {
        if ($value === null) {
            return null;
        }

        $plaintext = self::decrypt(self::storedString($value), self::modelContext($model, $key, $attributes), $model->getConnection());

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
     *
     * @throws DecryptException when the model was loaded without its {@see contextColumns()}
     */
    public function set(Model $model, string $key, #[\SensitiveParameter] mixed $value, #[\SensitiveParameter] array $attributes): ?string
    {
        if ($value instanceof SensitiveParameterValue) {
            $value = $value->getValue();
        }

        if ($value === null) {
            return null;
        }

        $rowContext = self::modelContext($model, $key, $attributes);

        if ($this->type === 'array') {
            try {
                $plaintext = json_encode($value, JSON_THROW_ON_ERROR);
            } catch (JsonException $exception) {
                // The native encoder's trace can include the entire input.
                throw new JsonException($exception->getMessage(), $exception->getCode());
            }

            return self::encrypt($plaintext, $rowContext);
        }

        if (! is_string($value)) {
            throw new InvalidArgumentException("The {$key} attribute must be a string.");
        }

        return self::encrypt($value, $rowContext);
    }

    /**
     * The columns that say which row, and whose, an encrypted value is. A
     * secret or a delivery handed to another endpoint in the database must not
     * sign or be sent there.
     *
     * @return list<string>
     */
    public static function contextColumns(string $table): array
    {
        return $table === 'webhook_endpoints' ? ['public_id'] : ['public_id', 'endpoint_id'];
    }

    /**
     * Names the one place a value may be read from.
     *
     * @param  array<array-key, mixed>  $row  at least the {@see contextColumns()}
     *
     * @throws DecryptException when one of them is not known
     */
    public static function rowContext(string $table, string $column, #[\SensitiveParameter] array $row): string
    {
        $context = [$table, $column];

        foreach (self::contextColumns($table) as $contextColumn) {
            $identifier = $row[$contextColumn] ?? null;

            if ((! is_string($identifier) && ! is_int($identifier)) || $identifier === '') {
                throw new DecryptException("Reading or writing {$table}.{$column} needs the {$contextColumn} of its row.");
            }

            // Engines differ in the letter case they return a UUID in.
            $context[] = strtolower((string) $identifier);
        }

        return implode(':', $context);
    }

    /**
     * An unsaved model may get its endpoint after the value: until then the
     * value is encrypted for no endpoint, and the model encrypts it again.
     *
     * @param  array<string, mixed>  $attributes
     *
     * @throws DecryptException when the model was loaded without its {@see contextColumns()}
     */
    private static function modelContext(Model $model, string $column, #[\SensitiveParameter] array $attributes): string
    {
        return self::rowContext($model->getTable(), $column, $model->exists ? $attributes : [...$attributes, 'endpoint_id' => $attributes['endpoint_id'] ?? 'none']);
    }

    /**
     * Encrypt with the current `APP_KEY` and `app.cipher` in the current envelope.
     *
     * @param  string  $rowContext  from {@see rowContext()}
     */
    public static function encrypt(#[\SensitiveParameter] string $plaintext, string $rowContext): string
    {
        $key = self::readableKeys()[0];
        $cipher = self::configuredCipher();

        return implode(':', [
            self::FORMAT_VERSION,
            $cipher,
            self::keyId($key),
            self::boundEncrypter($key, $cipher, $rowContext)->encryptString($plaintext),
        ]);
    }

    /**
     * Decrypt the current envelope, or a legacy format while the upgrade
     * switch allows it and the conversion of this database is not recorded.
     *
     * @param  string  $rowContext  from {@see rowContext()}
     * @param  bool|Connection  $conversion  the connection the value was read from, whose record decides, or
     *                                       the {@see isConversionOpen()} a caller that reads many rows already knows
     *
     * @throws DecryptException on a refused legacy format, an unknown format
     *                          version or cipher, a key id no configured key
     *                          matches, or a payload that does not authenticate
     *                          for this row; the message carries no value
     */
    public static function decrypt(#[\SensitiveParameter] string $stored, string $rowContext, bool|Connection $conversion = false): string
    {
        if (self::isLegacy($stored)) {
            if (config('outbound.encryption.should_accept_legacy') !== true) {
                throw new DecryptException('The stored value uses a legacy encryption format, which outbound.encryption.should_accept_legacy does not allow.');
            }

            if (! ($conversion instanceof Connection ? self::isConversionStillOpen($conversion) : $conversion)) {
                throw new DecryptException('The stored value uses a legacy encryption format, refused because this database completed its conversion (or has not run the package migrations).');
            }
        }

        if (! str_contains($stored, ':')) {
            return self::hostEncrypter()->decryptString($stored);
        }

        // Laravel's base64 payload has no `:`, so exactly four parts or nothing.
        $parts = explode(':', $stored);

        if (count($parts) !== 4 || ! in_array($parts[0], [self::FORMAT_VERSION, self::UNBOUND_FORMAT_VERSION], true)) {
            throw new DecryptException('Unknown encrypted value format version.');
        }

        [$formatVersion, $cipher, $keyId, $payload] = $parts;

        foreach (self::readableKeys() as $candidateKey) {
            if (! hash_equals(self::keyId($candidateKey), $keyId)) {
                continue;
            }

            if (! Encrypter::supported($candidateKey, $cipher)) {
                throw new DecryptException('Unsupported cipher for the stored encrypted value.');
            }

            $encrypter = $formatVersion === self::FORMAT_VERSION
                ? self::boundEncrypter($candidateKey, $cipher, $rowContext)
                : new Encrypter($candidateKey, $cipher);

            return $encrypter->decryptString($payload);
        }

        throw new DecryptException('No configured APP_KEY, APP_PREVIOUS_KEYS or OUTBOUND_PREVIOUS_KEYS entry matches the stored key id.');
    }

    /**
     * Whether the database of this connection may still convert legacy values.
     * Without the table nothing can record the conversion, so they are refused
     * as well. Inside a transaction this can be an old answer: whoever converts
     * must also claim the record.
     */
    public static function isConversionOpen(Connection $connection): bool
    {
        return $connection->getSchemaBuilder()->hasTable(self::CONVERSIONS_TABLE)
            && ! $connection->table(self::CONVERSIONS_TABLE)->useWritePdo()->where('format', self::FORMAT_VERSION)->exists();
    }

    /**
     * {@see isConversionOpen()} as committed by any session, not as the
     * snapshot of the caller's transaction has it. Closed when that is unknown.
     * The record is on the write connection, so every question goes there.
     */
    private static function isConversionStillOpen(Connection $connection): bool
    {
        if (! self::isConversionOpen($connection)) {
            return false;
        }

        $isPostgres = $connection->getDriverName() === 'pgsql';

        // Above read committed, no PostgreSQL read sees rows committed after the snapshot.
        if ($isPostgres && $connection->scalar('show transaction_isolation', useReadPdo: false) !== 'read committed') {
            return false;
        }

        // Only a WAL database lets others commit while this session reads an old snapshot: ask in a new, read-only one.
        if ($connection->getDriverName() === 'sqlite' && $connection->scalar('pragma journal_mode', useReadPdo: false) === 'wal') {
            $databasePath = $connection->scalar("select file from pragma_database_list where name = 'main'", useReadPdo: false);

            try {
                $freshSession = new Sqlite('sqlite:'.(is_string($databasePath) ? $databasePath : ''), options: [Sqlite::ATTR_OPEN_FLAGS => Sqlite::OPEN_READONLY]);

                return self::isConversionOpen(new SQLiteConnection($freshSession, '', $connection->getTablePrefix()));
            } catch (PDOException) {
                return false;
            }
        }

        // On MySQL and MariaDB only a locking read leaves the snapshot. PostgreSQL would refuse one in a read-only transaction.
        return $connection->table(self::CONVERSIONS_TABLE)->useWritePdo()->where('format', self::FORMAT_VERSION)
            ->when(! $isPostgres, static fn (Builder $query): Builder => $query->sharedLock())
            ->value('format') === null;
    }

    /** Whether a stored value is in a format that is not tied to its row. */
    public static function isLegacy(string $stored): bool
    {
        return ! str_contains($stored, ':') || str_starts_with($stored, self::UNBOUND_FORMAT_VERSION.':');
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
     * Laravel's encrypter takes no associated data, so the row goes into the
     * key: HKDF gives every place its own, for CBC and GCM alike.
     */
    private static function boundEncrypter(#[\SensitiveParameter] string $key, string $cipher, string $rowContext): Encrypter
    {
        return new Encrypter(hash_hkdf('sha256', $key, strlen($key), "qiick-outbound-v2:{$cipher}:{$rowContext}"), $cipher);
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

    private static function storedString(#[\SensitiveParameter] mixed $value): string
    {
        if (! is_string($value)) {
            throw new DecryptException('The encrypted value is not a string.');
        }

        return $value;
    }
}
