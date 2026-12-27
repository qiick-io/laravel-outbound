<?php

declare(strict_types=1);

namespace Qiick\Outbound\Console\Commands;

use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Qiick\Outbound\Crypto\VersionedEncryptedCast;
use Qiick\Outbound\Models\WebhookDelivery;
use Qiick\Outbound\Webhooks\WebhookException;
use Qiick\Outbound\Webhooks\WebhookSecret;
use stdClass;
use Throwable;
use UnexpectedValueException;

/**
 * Rewrites every encrypted column that is not yet under the current envelope,
 * `APP_KEY` and `app.cipher`, so an old key can leave `APP_PREVIOUS_KEYS` and an
 * old cipher stops being read. A row in a legacy format is rewritten only while
 * `outbound.encryption.should_accept_legacy` is on, and only when the value is
 * one its column can hold (a body must match its `payload_hash`): rewriting
 * ties it to the row for good.
 *
 * The first complete run records in the database that the conversion is done,
 * and no later run accepts a legacy row, whatever the switch says. The rows,
 * the record and `outbound:check` belong to one transaction: if anything fails,
 * nothing changes. Later runs, such as a key rotation, commit row by row.
 * A run that finds the conversion recorded by a parallel one checks the rows
 * as they are now, not as an older snapshot of its caller's transaction has them.
 *
 * Reads and writes the raw column, never the decrypted value, through the
 * query builder: no model event or log line carries a secret. Each row is
 * updated only while it still holds the ciphertext that was read, so a
 * concurrent write is never overwritten. A row it cannot decrypt is counted,
 * left unchanged and makes the command exit non-zero; the output names the
 * table and column, never a value.
 *
 * @internal
 */
final class ReencryptOutboundCommand extends Command
{
    /** Encrypted delivery bodies can be large even before they are decoded, as in the exporter. */
    private const int BATCH_SIZE = 25;

    /** @var string */
    protected $signature = 'outbound:reencrypt
        {--dry-run : Count the rows that would be rewritten, and change nothing}';

    /** @var string */
    protected $description = 'Re-encrypt webhook secrets, headers and bodies with the current APP_KEY and cipher';

    public function handle(Connection $connection): int
    {
        if (! $connection->getSchemaBuilder()->hasTable(VersionedEncryptedCast::CONVERSIONS_TABLE)) {
            $this->error('database: table '.VersionedEncryptedCast::CONVERSIONS_TABLE.' is missing (run the migrations).');

            return self::FAILURE;
        }

        $isDryRun = $this->option('dry-run') === true;
        $isConversionOpen = VersionedEncryptedCast::isConversionOpen($connection);

        return $isDryRun || ! $isConversionOpen
            ? $this->rewriteRows($connection, $isDryRun, $isConversionOpen, isLocking: false)
            : $this->completeConversion($connection);
    }

    private function completeConversion(Connection $connection): int
    {
        $startingTransactionLevel = $connection->transactionLevel();
        $connection->beginTransaction();

        try {
            // Recorded first: a parallel run waits on this key, then finds the conversion closed.
            $isConversionOpen = $connection->table(VersionedEncryptedCast::CONVERSIONS_TABLE)->insertOrIgnore([
                'format' => VersionedEncryptedCast::FORMAT_VERSION,
                'completed_at' => CarbonImmutable::now('UTC'),
            ]) === 1;
            $exitCode = $this->rewriteRows($connection, false, $isConversionOpen, isLocking: true);

            if (! $isConversionOpen) {
                // The run that recorded it passed the strict check, which here could read an old snapshot.
                $connection->commit();

                return $exitCode;
            }

            if ($exitCode === self::SUCCESS && $this->passesStrictCheck()) {
                $connection->commit();
                $this->info('The legacy conversion is complete and recorded: legacy rows are refused from now on.');

                return self::SUCCESS;
            }

            $this->error('The legacy conversion did not complete, so every change of this run was rolled back. Fix the problems above and run outbound:reencrypt again.');

            return self::FAILURE;
        } finally {
            if ($connection->transactionLevel() > $startingTransactionLevel) {
                $connection->rollBack();
            }
        }
    }

    /** The deploy check as it runs after the upgrade, without the switch. */
    private function passesStrictCheck(): bool
    {
        $shouldAcceptLegacy = config('outbound.encryption.should_accept_legacy');
        config(['outbound.encryption.should_accept_legacy' => false]);

        try {
            return $this->call('outbound:check') === self::SUCCESS;
        } finally {
            config(['outbound.encryption.should_accept_legacy' => $shouldAcceptLegacy]);
        }
    }

    /**
     * @param  bool  $isLocking  read the latest committed rows, also under MySQL's repeatable read
     */
    private function rewriteRows(Connection $connection, bool $isDryRun, bool $isConversionOpen, bool $isLocking): int
    {
        $isLegacyAccepted = $isConversionOpen && config('outbound.encryption.should_accept_legacy') === true;
        $hasUnreadableRows = false;
        $encryptedColumnsByTable = [
            'webhook_endpoint_secrets' => 'secret',
            'webhook_endpoints' => 'headers',
            'webhook_deliveries' => 'payload',
        ];

        foreach ($encryptedColumnsByTable as $table => $column) {
            $staleRowCount = 0;
            $unreadableRowCount = 0;
            $refusedLegacyRowCount = 0;
            $invalidRowCount = 0;
            $selectedColumns = ['id', ...VersionedEncryptedCast::contextColumns($table), $column, ...($column === 'payload' ? ['payload_hash'] : [])];
            $rows = $connection->table($table)->select($selectedColumns)->whereNotNull($column)
                ->when($isLocking, static fn (Builder $query): Builder => $query->lockForUpdate())->lazyById(self::BATCH_SIZE);

            /** @var stdClass $row */
            foreach ($rows as $row) {
                $storedValue = $row->{$column};

                if (! is_string($storedValue)) {
                    continue;
                }

                $isLegacy = VersionedEncryptedCast::isLegacy($storedValue);

                if ($isLegacy && ! $isLegacyAccepted) {
                    $refusedLegacyRowCount++;

                    continue;
                }

                // Every row is authenticated first: a corrupt row in the current envelope is reported, not skipped.
                try {
                    $rowContext = VersionedEncryptedCast::rowContext($table, $column, (array) $row);
                    $plaintext = VersionedEncryptedCast::decrypt($storedValue, $rowContext, $isConversionOpen);
                } catch (Throwable) {
                    $unreadableRowCount++;

                    continue;
                }

                // The application itself wrote a current secret or header map; only a body is always checked.
                if (($isLegacy || $column === 'payload') && ! $this->isValidValue($column, $plaintext, $row->payload_hash ?? null)) {
                    $invalidRowCount++;

                    continue;
                }

                if (VersionedEncryptedCast::isCurrent($storedValue)) {
                    continue;
                }

                $reencryptedValue = VersionedEncryptedCast::encrypt($plaintext, $rowContext);

                // A row changed since it was read is not counted: its writer already encrypted it.
                $staleRowCount += $isDryRun ? 1 : $connection->table($table)
                    ->where('id', $row->id)
                    ->where($column, $storedValue)
                    ->update([$column => $reencryptedValue]);
            }

            $verb = $isDryRun ? 'Would re-encrypt' : 'Re-encrypted';
            $this->info("{$verb} {$staleRowCount} rows of {$table}.{$column}.");

            if ($unreadableRowCount > 0) {
                $hasUnreadableRows = true;
                $this->error("{$unreadableRowCount} rows of {$table}.{$column} could not be decrypted with APP_KEY, APP_PREVIOUS_KEYS or OUTBOUND_PREVIOUS_KEYS; they were left unchanged.");
            }

            if ($invalidRowCount > 0) {
                $hasUnreadableRows = true;
                $reason = match ($column) {
                    'secret' => 'do not hold a whsec_ secret',
                    'headers' => 'do not hold a map of header names to strings',
                    'payload' => 'do not match their payload_hash',
                };
                $this->error("{$invalidRowCount} rows of {$table}.{$column} {$reason}; they were left unchanged and are never sent.");
            }

            if ($refusedLegacyRowCount > 0) {
                $hasUnreadableRows = true;
                $refusal = $isConversionOpen
                    ? 'refused while outbound.encryption.should_accept_legacy is off'
                    : 'refused because this database already completed its conversion';
                $this->error("{$refusedLegacyRowCount} rows of {$table}.{$column} use a legacy encryption format, {$refusal}; they were left unchanged. See UPGRADING.md#encrypted-columns.");
            }
        }

        return $hasUnreadableRows ? self::FAILURE : self::SUCCESS;
    }

    /**
     * Whether a decrypted value is one the package could have stored there.
     *
     * @param  'secret'|'headers'|'payload'  $column
     */
    private function isValidValue(string $column, #[\SensitiveParameter] string $plaintext, mixed $payloadHash): bool
    {
        if ($column === 'headers') {
            $headers = json_decode($plaintext, true);

            return is_array($headers)
                && array_filter($headers, is_string(...)) === $headers
                && array_filter(array_keys($headers), is_string(...)) === array_keys($headers);
        }

        try {
            if ($column === 'secret') {
                WebhookSecret::parse($plaintext);

                return true;
            }

            return (new WebhookDelivery)->forceFill(['payload_hash' => $payloadHash])->payloadMatches($plaintext);
        } catch (WebhookException|UnexpectedValueException) {
            return false;
        }
    }
}
