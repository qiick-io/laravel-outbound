<?php

declare(strict_types=1);

namespace Qiick\Outbound\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Database\ConnectionInterface;
use Qiick\Outbound\Crypto\VersionedEncryptedCast;
use stdClass;
use Throwable;

/**
 * Rewrites every encrypted column that is not yet under the current envelope,
 * `APP_KEY` and `app.cipher`, so an old key can leave `APP_PREVIOUS_KEYS` and a
 * legacy bare Laravel payload or an old cipher stops being read.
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
    /** Table => encrypted column. */
    private const array ENCRYPTED_COLUMNS = [
        'webhook_endpoint_secrets' => 'secret',
        'webhook_endpoints' => 'headers',
        'webhook_deliveries' => 'payload',
    ];

    /** @var string */
    protected $signature = 'outbound:reencrypt
        {--dry-run : Count the rows that would be rewritten, and change nothing}';

    /** @var string */
    protected $description = 'Re-encrypt webhook secrets, headers and bodies with the current APP_KEY and cipher';

    public function handle(ConnectionInterface $connection): int
    {
        $isDryRun = $this->option('dry-run') === true;
        $hasUnreadableRows = false;

        foreach (self::ENCRYPTED_COLUMNS as $table => $column) {
            $staleRowCount = 0;
            $unreadableRowCount = 0;

            $connection->table($table)
                ->select(['id', $column])
                ->whereNotNull($column)
                ->chunkById(500, function ($rows) use ($connection, $table, $column, $isDryRun, &$staleRowCount, &$unreadableRowCount): void {
                    /** @var stdClass $row */
                    foreach ($rows as $row) {
                        $storedValue = $row->{$column};

                        if (! is_string($storedValue) || VersionedEncryptedCast::isCurrent($storedValue)) {
                            continue;
                        }

                        try {
                            $reencryptedValue = VersionedEncryptedCast::encrypt(VersionedEncryptedCast::decrypt($storedValue));
                        } catch (Throwable) {
                            $unreadableRowCount++;

                            continue;
                        }

                        $staleRowCount++;

                        if (! $isDryRun) {
                            $connection->table($table)
                                ->where('id', $row->id)
                                ->where($column, $storedValue)
                                ->update([$column => $reencryptedValue]);
                        }
                    }
                });

            $verb = $isDryRun ? 'Would re-encrypt' : 'Re-encrypted';
            $this->info("{$verb} {$staleRowCount} rows of {$table}.{$column}.");

            if ($unreadableRowCount > 0) {
                $hasUnreadableRows = true;
                $this->error("{$unreadableRowCount} rows of {$table}.{$column} could not be decrypted with APP_KEY or APP_PREVIOUS_KEYS; they were left unchanged.");
            }
        }

        return $hasUnreadableRows ? self::FAILURE : self::SUCCESS;
    }
}
