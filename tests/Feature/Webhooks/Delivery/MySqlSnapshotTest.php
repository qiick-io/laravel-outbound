<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Qiick\Outbound\Delivery\DatabaseDeliveryStore;
use Qiick\Outbound\Delivery\WebhookDeliveryCoordinator;
use Qiick\Outbound\Models\WebhookEndpoint;
use Qiick\Outbound\Webhooks\DatabaseWebhookSecretResolver;
use Qiick\Outbound\Webhooks\SecretRotator;
use Qiick\Outbound\Webhooks\WebhookMessage;

beforeEach(function (): void {
    $connection = DB::connection();

    if ($connection->getDriverName() !== 'mysql') {
        $this->markTestSkipped('Uses InnoDB repeatable-read snapshots.');
    }

    config()->set('database.connections.outbound_snapshot', config("database.connections.{$connection->getName()}"));
    $this->snapshotConnection = DB::connection('outbound_snapshot');
    $this->snapshotConnection->statement('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
    $this->snapshotConnection->statement('SET SESSION innodb_lock_wait_timeout = 3');
    $this->endpoint = (new WebhookEndpoint)->forceFill(['url' => 'https://receiver.example/hook', 'max_concurrency' => 1]);
    $this->endpoint->save();
});

afterEach(function (): void {
    if (isset($this->snapshotConnection)) {
        $this->snapshotConnection->rollBack(0);
        DB::purge('outbound_snapshot');
    }

    if (isset($this->endpoint)) {
        $this->endpoint->deliveries()->delete();
        $this->endpoint->subscriptions()->delete();
        $this->endpoint->secrets()->delete();
        $this->endpoint->forceDelete();
    }
});

/** Make the Testbench fixtures visible to the second connection. */
function commitMySqlSnapshotFixtures(): void
{
    $connection = DB::connection();

    while ($connection->transactionLevel() > 0) {
        $connection->commit();
    }
}

it('honours the last endpoint slot after waiting for its lock on mysql', function (): void {
    if (! function_exists('pcntl_fork')) {
        $this->markTestSkipped('Needs pcntl for a concurrent database session.');
    }

    $this->endpoint->subscriptions()->create(['event_type' => 'invoice.paid']);
    $coordinator = app(WebhookDeliveryCoordinator::class);
    $first = $coordinator->dispatch(new WebhookMessage('msg_first', 'invoice.paid', CarbonImmutable::now(), []))->sole();
    $second = $coordinator->dispatch(new WebhookMessage('msg_second', 'invoice.paid', CarbonImmutable::now(), []))->sole();
    $store = app(DatabaseDeliveryStore::class);
    commitMySqlSnapshotFixtures();

    $connection = DB::connection();
    $connection->disconnect();
    $this->snapshotConnection->disconnect();
    $sockets = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    expect($sockets)->not->toBeFalse();
    [$owner, $waiter] = $sockets;
    stream_set_timeout($owner, 12);
    stream_set_timeout($waiter, 12);
    $workerId = pcntl_fork();

    if ($workerId === 0) {
        fclose($owner);
        $workerConnection = DB::connection();
        $workerConnection->statement('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $workerConnection->statement('SET SESSION innodb_lock_wait_timeout = 10');
        fwrite($waiter, $workerConnection->scalar('SELECT CONNECTION_ID()')."\n");

        if (fgets($waiter) !== "claim\n") {
            exit(1);
        }

        fwrite($waiter, $store->claim($second->id, 60, 1) === null ? "full\n" : "claimed\n");
        exit(0);
    }

    fclose($waiter);
    expect($workerId)->toBeGreaterThan(0);

    try {
        $threadId = (int) fgets($owner);
        expect($threadId)->toBeGreaterThan(0);
        $connection->beginTransaction();
        expect($store->claim($first->id, 60, 1))->not->toBeNull();
        fwrite($owner, "claim\n");

        // Wait for the server to confirm the SELECT has reached the endpoint
        // lock. Only then commit the lease that fills the last slot.
        $timeout = microtime(true) + 5;

        do {
            $isWaiting = $connection->table('performance_schema.data_lock_waits as waits')
                ->join('performance_schema.threads as threads', 'threads.THREAD_ID', '=', 'waits.REQUESTING_THREAD_ID')
                ->where('threads.PROCESSLIST_ID', $threadId)
                ->exists();
            usleep(1_000);
        } while (! $isWaiting && microtime(true) < $timeout);

        expect($isWaiting)->toBeTrue();
        $connection->commit();
        expect(fgets($owner))->toBe("full\n")
            ->and($second->refresh()->claimed_until)->toBeNull();
    } finally {
        $connection->rollBack(0);
        fclose($owner);
        pcntl_waitpid($workerId, $workerStatus);
    }

    expect(pcntl_wifexited($workerStatus) && pcntl_wexitstatus($workerStatus) === 0)->toBeTrue();
});

it('rotates the current primary inside a mysql caller transaction', function (): void {
    $rotator = app(SecretRotator::class);
    $rotator->issue($this->endpoint);
    commitMySqlSnapshotFixtures();

    $this->snapshotConnection->beginTransaction();
    $this->snapshotConnection->table('webhook_endpoints')->where('id', $this->endpoint->id)->first();
    $previous = $rotator->rotate($this->endpoint, 0);

    $current = DB::usingConnection('outbound_snapshot', fn () => $rotator->rotate($this->endpoint, 0));
    $this->snapshotConnection->commit();

    expect(app(DatabaseWebhookSecretResolver::class)->signingSetFor($this->endpoint)->secretPublicIds())
        ->toBe([$current->public_id])
        ->and($previous->refresh()->revoked_at)->not->toBeNull();
});
