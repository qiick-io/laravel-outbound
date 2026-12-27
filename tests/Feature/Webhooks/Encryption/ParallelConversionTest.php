<?php

declare(strict_types=1);

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Connection;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Qiick\Outbound\Export\OutboundExporter;
use Qiick\Outbound\Models\WebhookEndpoint;

/*
 * Two outbound:reencrypt commands on two real sessions of a server database.
 * Only one may convert; the other must end on the rows as they are now, also
 * when its caller's transaction reads an older snapshot (MySQL's default).
 */

beforeEach(function (): void {
    $connection = DB::connection();

    if ($connection->getDriverName() === 'sqlite') {
        $this->markTestSkipped('Needs a server database shared by two sessions.');
    }

    $this->endpoint = WebhookEndpoint::query()->create(['url' => 'https://receiver.example/hook']);
    storeLegacyHeaders($this->endpoint);
    reopenLegacyConversion();

    while ($connection->transactionLevel() > 0) {
        $connection->commit();
    }

    config()->set('outbound.encryption.should_accept_legacy', true);
    config()->set('database.connections.outbound_parallel', config("database.connections.{$connection->getName()}"));
    $this->parallel = DB::connection('outbound_parallel');
});

afterEach(function (): void {
    if (! isset($this->parallel)) {
        return;
    }

    $this->parallel->rollBack(0);
    DB::purge('outbound_parallel');
    DB::connection()->rollBack(0);
    DB::table('webhook_deliveries')->delete();
    DB::table('webhook_endpoints')->delete();
    DB::table('webhook_encryption_conversions')->insertOrIgnore(['format' => 'v2', 'completed_at' => now()]);
});

function storeLegacyHeaders(WebhookEndpoint $endpoint): void
{
    DB::table('webhook_endpoints')->where('id', $endpoint->id)
        ->update(['headers' => app(Encrypter::class)->encryptString('{"X-Fixture":"a"}')]);
}

/** @return array{int, string} the exit code and the output */
function reencryptOn(Connection $connection): array
{
    return DB::usingConnection((string) $connection->getName(), static fn (): array => [Artisan::call('outbound:reencrypt'), Artisan::output()]);
}

it('succeeds without converting again when a parallel command completes first', function (bool $hasOlderSnapshot): void {
    if ($hasOlderSnapshot) {
        $this->parallel->beginTransaction();
        expect($this->parallel->table('webhook_endpoints')->sole()->headers)->not->toStartWith('v2:');
    }

    $default = DB::connection();
    $firstResult = null;
    $this->parallel->beforeExecuting(function (string $statement) use (&$firstResult, $default): void {
        // Both commands found the conversion open; the other one claims it first and commits.
        if ($firstResult === null && preg_match('/^insert .*webhook_encryption_conversions/', $statement) === 1) {
            $firstResult = [];
            $firstResult = reencryptOn($default);
        }
    });

    [$exitCode, $output] = reencryptOn($this->parallel);

    expect($firstResult[0])->toBe(0, $firstResult[1])
        ->and($firstResult[1])->toContain('Re-encrypted 1 rows of webhook_endpoints.headers.')
        ->and($exitCode)->toBe(0, $output)
        ->and($output)->toContain('Re-encrypted 0 rows of webhook_endpoints.headers.')
        ->not->toContain('complete and recorded')
        ->and($this->parallel->transactionLevel())->toBe($hasOlderSnapshot ? 1 : 0);
    $this->parallel->rollBack(0);
    expect($this->endpoint->refresh()->headers)->toBe(['X-Fixture' => 'a']);
})->with(['a transaction of its own' => false, 'a caller with an older snapshot' => true]);

it('converts a legacy row stored after the snapshot of its caller', function (): void {
    $this->parallel->beginTransaction();
    expect($this->parallel->table('webhook_endpoints')->count())->toBe(1);
    $later = WebhookEndpoint::query()->create(['url' => 'https://later.example/hook']);
    storeLegacyHeaders($later);

    [$exitCode, $output] = reencryptOn($this->parallel);
    $this->parallel->commit();

    expect($exitCode)->toBe(0, $output)
        ->and($output)->toContain('Re-encrypted 2 rows of webhook_endpoints.headers.')
        ->and($later->refresh()->headers)->toBe(['X-Fixture' => 'a']);
});

it('refuses legacy values a transaction read before another session completed the conversion', function (string $isolationLevel): void {
    $isMySqlFamily = $this->parallel->getDriverName() !== 'pgsql';
    $this->parallel->statement($isMySqlFamily
        ? "set session transaction isolation level {$isolationLevel}"
        : "set session characteristics as transaction isolation level {$isolationLevel}");
    $personId = '019ab0c4-9f3e-7d11-8a2b-3c4d5e6f7a8b';
    $delivery = $this->endpoint->deliveries()->make()->usePayload('{}')->forceFill([
        'event_id' => 'msg_1', 'event_type' => 'a', 'occurred_at' => now(), 'payload_version' => '1',
        'max_attempts' => 1, 'payload_expires_at' => now()->addDay(), 'subject_public_id' => $personId,
    ]);
    $delivery->save();
    DB::table('webhook_deliveries')->update(['payload' => app(Encrypter::class)->encryptString('{}')]);
    $export = fn (): array => DB::usingConnection('outbound_parallel', fn (): array => app(OutboundExporter::class)->export('1', $personId));

    $this->parallel->beginTransaction();
    $endpoint = WebhookEndpoint::on('outbound_parallel')->sole();
    $isSnapshotKept = $isolationLevel === 'repeatable read';

    if ($isMySqlFamily || ! $isSnapshotKept) {
        expect($endpoint->headers)->toBe(['X-Fixture' => 'a']);
        // The locking read of the open record would make the conversion wait for this transaction.
        $this->parallel->rollBack();
        $this->parallel->beginTransaction();
        $endpoint = WebhookEndpoint::on('outbound_parallel')->sole();
    }

    [$exitCode, $output] = reencryptOn(DB::connection());
    expect($exitCode)->toBe(0, $output)
        ->and(fn () => $endpoint->headers)->toThrow(DecryptException::class, 'completed its conversion');

    if ($isSnapshotKept) {
        // The transaction still sees the old rows and no record.
        expect($this->parallel->table('webhook_endpoints')->sole()->headers)->not->toStartWith('v2:')
            ->and($this->parallel->table('webhook_encryption_conversions')->exists())->toBeFalse()
            ->and($export)->toThrow(RuntimeException::class, 'Outbound export could not decrypt a delivery payload.');
    } else {
        expect($export()['webhook_deliveries']['rows'])->toHaveCount(1);
    }
})->with(['read committed', 'repeatable read']);

it('waits for the command that is converting, and converts only if that one rolls back', function (bool $doesFirstCommit): void {
    $connection = DB::connection();

    if (! function_exists('pcntl_fork')) {
        $this->markTestSkipped('Needs pcntl for a concurrent database session.');
    }

    $connection->disconnect();
    $this->parallel->disconnect();
    $sockets = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    expect($sockets)->not->toBeFalse();
    [$first, $second] = $sockets;
    stream_set_timeout($first, 20);
    stream_set_timeout($second, 20);
    $isPostgres = $connection->getDriverName() === 'pgsql';
    $processId = pcntl_fork();

    if ($processId === 0) {
        fclose($first);
        fwrite($second, DB::scalar($isPostgres ? 'select pg_backend_pid()' : 'select connection_id()')."\n");

        if (fgets($second) !== "run\n") {
            exit(1);
        }

        fwrite($second, json_encode(reencryptOn(DB::connection()), JSON_THROW_ON_ERROR)."\n");
        exit(0);
    }

    fclose($second);

    try {
        $sessionId = (int) fgets($first);
        expect($sessionId)->toBeGreaterThan(0);
        $connection->beginTransaction();
        expect(reencryptOn($connection)[0])->toBe(0);
        fwrite($first, "run\n");
        $timeout = microtime(true) + 8;

        do {
            // innodb_trx is the one view MySQL and MariaDB both have; it refreshes only after 100 ms without a read.
            $isWaiting = $isPostgres
                ? $this->parallel->table('pg_stat_activity')->where('pid', $sessionId)->where('wait_event_type', 'Lock')->exists()
                : $this->parallel->table('information_schema.innodb_trx')->where('trx_mysql_thread_id', $sessionId)->where('trx_state', 'LOCK WAIT')->exists();
            usleep(150_000);
        } while (! $isWaiting && microtime(true) < $timeout);

        expect($isWaiting)->toBeTrue();
        $doesFirstCommit ? $connection->commit() : $connection->rollBack();
        [$exitCode, $output] = json_decode((string) fgets($first), true, flags: JSON_THROW_ON_ERROR);
        expect($exitCode)->toBe(0, $output)
            ->and($output)->toContain('Re-encrypted '.($doesFirstCommit ? 0 : 1).' rows of webhook_endpoints.headers.');
    } finally {
        $connection->rollBack(0);
        fclose($first);
        pcntl_waitpid($processId, $status);
    }

    expect(pcntl_wifexited($status) && pcntl_wexitstatus($status) === 0)->toBeTrue()
        ->and($this->endpoint->refresh()->headers)->toBe(['X-Fixture' => 'a'])
        ->and(DB::table('webhook_encryption_conversions')->count())->toBe(1);
})->with(['the first commits' => true, 'the first rolls back' => false]);
