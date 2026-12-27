<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Qiick\Outbound\Delivery\DatabaseDeliveryStore;
use Qiick\Outbound\Delivery\WebhookDeliveryCoordinator;
use Qiick\Outbound\Enums\WebhookDeliveryStatusEnum;
use Qiick\Outbound\Export\OutboundExporter;
use Qiick\Outbound\Http\OutboundHttpLimits;
use Qiick\Outbound\Http\PinnedHttpClient;
use Qiick\Outbound\Models\WebhookDelivery;
use Qiick\Outbound\Models\WebhookEndpoint;
use Qiick\Outbound\Ssrf\RemoteUrlGuard;
use Qiick\Outbound\Testing\FakeHostResolver;
use Qiick\Outbound\Tests\Support\RecordingTransferHandler;
use Qiick\Outbound\Webhooks\SecretRotator;
use Qiick\Outbound\Webhooks\WebhookException;
use Qiick\Outbound\Webhooks\WebhookMessage;

/*
 * A delivery belongs to the organisation saved on it at dispatch. When its
 * endpoint later moves to another organisation, the old body is never signed
 * with the new organisation's secrets and sent: not by the worker, not right
 * before the transport, and not by a single or bulk redelivery. The snapshot
 * itself stays as it was.
 */

const MOVE_ORGANISATION = 'aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee';

const MOVE_OTHER_ORGANISATION = 'bbbbbbbb-cccc-4ddd-8eee-ffffffffffff';

beforeEach(function (): void {
    config()->set('outbound.webhooks.retry_jitter_seconds', 0);
    $this->transfer = new RecordingTransferHandler;
    $this->app->instance(PinnedHttpClient::class, PinnedHttpClient::forTesting(
        new HttpFactory,
        new RemoteUrlGuard(new FakeHostResolver(answers: ['hooks.example.com' => ['93.184.216.34']])),
        $this->app->make(OutboundHttpLimits::class),
        static fn (): float => 1_000.0,
        $this->transfer,
    ));
});

function movedEndpointDelivery(?string $fromOrganisationId, ?string $toOrganisationId): WebhookDelivery
{
    $endpoint = (new WebhookEndpoint)->forceFill([
        'url' => 'https://hooks.example.com/receive',
        'organisation_id' => $fromOrganisationId,
        'max_concurrency' => 10,
    ]);
    $endpoint->save();
    $endpoint->subscriptions()->create(['event_type' => 'person.updated']);
    app(SecretRotator::class)->issue($endpoint);

    app(WebhookDeliveryCoordinator::class)->dispatch(
        new WebhookMessage('msg_'.Str::random(6), 'person.updated', new DateTimeImmutable, ['email' => 'person@example.com']),
        organisationId: $fromOrganisationId,
    );

    $endpoint->forceFill(['organisation_id' => $toOrganisationId])->save();

    return WebhookDelivery::query()->where('endpoint_id', $endpoint->id)->sole();
}

it('never sends a pending delivery to an endpoint that moved to another organisation', function (?string $fromOrganisationId, ?string $toOrganisationId): void {
    $delivery = movedEndpointDelivery($fromOrganisationId, $toOrganisationId);

    app(WebhookDeliveryCoordinator::class)->work(10);

    expect($this->transfer->requests)->toBe([])
        ->and($delivery->refresh()->status)->toBe(WebhookDeliveryStatusEnum::Pending)
        ->and($delivery->organisation_id)->toBe($fromOrganisationId)
        ->and(app(DatabaseDeliveryStore::class)->claim($delivery->id, 60, 10))->toBeNull();
})->with([
    'to another organisation' => [MOVE_ORGANISATION, MOVE_OTHER_ORGANISATION],
    'from the instance' => [null, MOVE_ORGANISATION],
    'to the instance' => [MOVE_ORGANISATION, null],
]);

it('still sends when the endpoint stays in the organisation', function (?string $organisationId): void {
    movedEndpointDelivery($organisationId, $organisationId);

    app(WebhookDeliveryCoordinator::class)->work(10);

    expect($this->transfer->requests)->toHaveCount(1);
})->with([MOVE_ORGANISATION, null]);

it('stops a claimed delivery right before the transport once the endpoint has moved', function (): void {
    $delivery = movedEndpointDelivery(MOVE_ORGANISATION, MOVE_ORGANISATION);
    $store = app(DatabaseDeliveryStore::class);

    $claim = $store->claim($delivery->id, 60, 10);
    expect($claim)->not->toBeNull()
        ->and($store->isSendable($claim))->toBeTrue();

    $delivery->endpoint->forceFill(['organisation_id' => MOVE_OTHER_ORGANISATION])->save();

    expect($store->isSendable($claim))->toBeFalse();
});

it('refuses a single redelivery after the endpoint moved, and the bulk one skips it', function (): void {
    $delivery = movedEndpointDelivery(MOVE_ORGANISATION, MOVE_OTHER_ORGANISATION);
    $delivery->forceFill(['status' => WebhookDeliveryStatusEnum::Exhausted])->save();
    $coordinator = app(WebhookDeliveryCoordinator::class);

    expect(fn () => $coordinator->redeliver($delivery->refresh()))
        ->toThrow(WebhookException::class, 'The endpoint has moved to another organisation since this delivery; it cannot be redelivered.')
        ->and($coordinator->redeliverRange(
            $delivery->endpoint,
            CarbonImmutable::now()->subHour(),
            CarbonImmutable::now()->addHour(),
            [WebhookDeliveryStatusEnum::Exhausted],
        ))->toBe(0)
        ->and($delivery->refresh()->status)->toBe(WebhookDeliveryStatusEnum::Exhausted)
        ->and($delivery->organisation_id)->toBe(MOVE_ORGANISATION);
});

it('leaves out the secret of an endpoint that moves while the export runs', function (): void {
    $userId = (int) DB::table('users')->insertGetId(['name' => 'Person', 'email' => 'person-'.Str::random(8).'@example.com', 'password' => 'x']);
    $endpoint = (new WebhookEndpoint)->forceFill([
        'url' => 'https://hooks.example.com/receive',
        'organisation_id' => MOVE_ORGANISATION,
        'created_by' => $userId,
    ]);
    $endpoint->save();
    $newSecretPublicId = null;

    // Between the endpoint read and the secret read, the endpoint moves and
    // the new organisation issues its secret.
    DB::listen(function (QueryExecuted $query) use ($endpoint, &$newSecretPublicId): void {
        if ($newSecretPublicId === null && str_contains($query->sql, 'created_by')) {
            $newSecretPublicId = 'pending';
            $endpoint->forceFill(['organisation_id' => MOVE_OTHER_ORGANISATION])->save();
            $newSecretPublicId = app(SecretRotator::class)->issue($endpoint)->public_id;
        }
    });

    $export = app(OutboundExporter::class)->export((string) $userId, (string) Str::uuid(), organisationId: MOVE_ORGANISATION);

    expect($newSecretPublicId)->toBeString()->not->toBe('pending')
        ->and(array_column($export['webhook_endpoints']['rows'], 'public_id'))->not->toContain($newSecretPublicId);
});

it('reads claim capacity and the final organisation check from the writer', function (int $concurrency): void {
    // Start the suite's own transaction first, so the split connection below stays outside it.
    DB::select('select 1');

    $writerPath = tempnam(sys_get_temp_dir(), 'outbound-writer-');
    $replicaPath = tempnam(sys_get_temp_dir(), 'outbound-replica-');
    config()->set('database.connections.outbound_split', [
        'driver' => 'sqlite',
        'read' => ['database' => $replicaPath],
        'write' => ['database' => $writerPath],
        // Sticky while the fixture is built; the check below forgets it.
        'sticky' => true,
        'prefix' => '',
        'foreign_key_constraints' => true,
    ]);
    $suiteConnection = config('database.default');
    config()->set('database.default', 'outbound_split');
    $this->artisan('migrate', ['--database' => 'outbound_split'])->assertSuccessful();

    try {
        $delivery = movedEndpointDelivery(MOVE_ORGANISATION, MOVE_ORGANISATION);
        $delivery->endpoint->forceFill(['max_concurrency' => $concurrency])->save();
        app(WebhookDeliveryCoordinator::class)->dispatch(
            new WebhookMessage('msg_backlog', 'person.updated', new DateTimeImmutable, []),
            organisationId: MOVE_ORGANISATION,
        );
        $backlog = $delivery->endpoint->deliveries()->where('event_id', 'msg_backlog')->sole();
        $free = movedEndpointDelivery(null, null);

        // The replica has both endpoints' backlogs but has not seen the lease.
        copy($writerPath, $replicaPath);
        $store = app(DatabaseDeliveryStore::class);
        $claim = $store->claim($delivery->id, 60, 10);
        expect($claim)->not->toBeNull();

        $connection = DB::connection('outbound_split');
        $connection->forgetRecordModificationState();
        expect($connection->table('webhook_deliveries')->where('id', $delivery->id)->value('claimed_until'))->toBeNull()
            ->and(array_column($store->dueCandidates($concurrency, 10), 'deliveryId'))->toBe($concurrency === 1 ? [$free->id] : [$backlog->id, $free->id]);

        $connection->table('webhook_endpoints')->where('id', $delivery->endpoint_id)->update(['organisation_id' => MOVE_OTHER_ORGANISATION]);
        $connection->forgetRecordModificationState();

        expect($connection->table('webhook_endpoints')->where('id', $delivery->endpoint_id)->value('organisation_id'))->toBe(MOVE_ORGANISATION)
            ->and($store->isSendable($claim))->toBeFalse();
    } finally {
        config()->set('database.default', $suiteConnection);
        DB::purge('outbound_split');
        @unlink($writerPath);
        @unlink($replicaPath);
    }
})->with(['saturated endpoint' => 1, 'one free slot' => 2]);
