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
    $this->endpoint = WebhookEndpoint::query()->create(['url' => 'https://receiver.example/hook', 'max_concurrency' => 1]);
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

it('honours the last endpoint slot across mysql snapshots', function (): void {
    $this->endpoint->subscriptions()->create(['event_type' => 'invoice.paid']);
    $coordinator = app(WebhookDeliveryCoordinator::class);
    $first = $coordinator->dispatch(new WebhookMessage('msg_first', 'invoice.paid', CarbonImmutable::now(), []))->sole();
    $second = $coordinator->dispatch(new WebhookMessage('msg_second', 'invoice.paid', CarbonImmutable::now(), []))->sole();
    $store = app(DatabaseDeliveryStore::class);
    commitMySqlSnapshotFixtures();

    $this->snapshotConnection->beginTransaction();
    $this->snapshotConnection->table('webhook_deliveries')->where('id', $first->id)->first();
    expect($store->claim($first->id, 60, 1))->not->toBeNull();

    expect(DB::usingConnection('outbound_snapshot', fn () => $store->claim($second->id, 60, 1)))->toBeNull();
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
