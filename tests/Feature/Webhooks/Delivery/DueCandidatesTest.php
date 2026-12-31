<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Qiick\Outbound\Data\DeliveryCandidateData;
use Qiick\Outbound\Delivery\DatabaseDeliveryStore;
use Qiick\Outbound\Models\WebhookDelivery;
use Qiick\Outbound\Models\WebhookEndpoint;

/*
 * The candidate batch of one worker turn and the worker time accounts, read
 * straight from the store: a run refills its batch, so the outcome of a run
 * alone does not show how a single batch is put together.
 */

beforeEach(function (): void {
    CarbonImmutable::setTestNow('2026-11-23 10:00:00');
});

afterEach(function (): void {
    CarbonImmutable::setTestNow();
});

/** @param array<string, mixed> $attributes */
function candidateEndpoint(array $attributes = []): WebhookEndpoint
{
    $endpoint = (new WebhookEndpoint)->forceFill(['url' => 'https://hooks.example.com/receive', ...$attributes]);
    $endpoint->save();

    return $endpoint;
}

function dueDelivery(WebhookEndpoint $endpoint, string $dueAt = '2026-11-23 09:00:00'): WebhookDelivery
{
    $delivery = $endpoint->deliveries()->make([
        'event_id' => 'msg_'.Str::random(12),
        'event_type' => 'invoice.paid',
        'occurred_at' => now(),
        'payload_version' => '1',
        'max_attempts' => 10,
    ])->usePayload('{}')->forceFill([
        'next_attempt_at' => $dueAt,
        'organisation_id' => $endpoint->organisation_id,
        'payload_expires_at' => now()->addDays(30),
    ]);
    $delivery->save();

    return $delivery;
}

/**
 * @param  array<int, int>  $excludedEndpointIds
 * @return list<DeliveryCandidateData>
 */
function batch(int $limit, array $excludedEndpointIds = []): array
{
    return app(DatabaseDeliveryStore::class)->dueCandidates($limit, 10, $excludedEndpointIds);
}

it('lets every unit contribute its first endpoint before any unit its second, up to the limit', function (int $limit, array $expectedEndpoints): void {
    $first = (string) Str::uuid();
    $second = (string) Str::uuid();
    $endpoints = [
        'a1' => candidateEndpoint(['organisation_id' => $first]),
        'a2' => candidateEndpoint(['organisation_id' => $first]),
        'a3' => candidateEndpoint(['organisation_id' => $first]),
        'b1' => candidateEndpoint(['organisation_id' => $second]),
    ];

    foreach ($endpoints as $endpoint) {
        dueDelivery($endpoint);
    }

    $names = array_flip(array_map(static fn (WebhookEndpoint $endpoint): int => $endpoint->id, $endpoints));

    expect(array_map(static fn (DeliveryCandidateData $candidate): string => $names[$candidate->endpointId], batch($limit)))
        ->toEqualCanonicalizing($expectedEndpoints);
})->with([
    'limit 1' => [1, ['a1']],
    'limit 2' => [2, ['a1', 'b1']],
    'limit 3' => [3, ['a1', 'b1', 'a2']],
    'limit 10' => [10, ['a1', 'b1', 'a2', 'a3']],
]);

it('orders a unit\'s candidates by due time, then by delivery id', function (): void {
    $organisation = (string) Str::uuid();
    $older = candidateEndpoint(['organisation_id' => $organisation]);
    $newer = candidateEndpoint(['organisation_id' => $organisation]);
    // Ids run against due times, and the endpoint with the earliest delivery
    // holds the later of the two tied ones.
    $tied = dueDelivery($older, '2026-11-23 09:30:00');
    $late = dueDelivery($older, '2026-11-23 09:50:00');
    $tiedLater = dueDelivery($newer, '2026-11-23 09:30:00');
    $early = dueDelivery($newer, '2026-11-23 09:10:00');

    expect(array_column(batch(10), 'deliveryId'))->toBe([$early->id, $tied->id, $tiedLater->id, $late->id])
        ->and(batch(10)[0]->nextAttemptAt)->toBe(CarbonImmutable::parse('2026-11-23 09:10:00')->getTimestamp());
});

it('takes no more candidates from an endpoint than it has free slots', function (): void {
    $endpoint = candidateEndpoint(['max_concurrency' => 3]);
    $held = dueDelivery($endpoint);

    foreach (range(1, 3) as $n) {
        dueDelivery($endpoint);
    }

    $held->forceFill(['claimed_until' => '2026-11-23 10:01:00'])->save();

    expect(batch(10))->toHaveCount(2);
});

it('leaves out excluded endpoints without counting them towards the limit', function (): void {
    $excluded = candidateEndpoint(['organisation_id' => (string) Str::uuid()]);
    $kept = candidateEndpoint(['organisation_id' => (string) Str::uuid()]);
    dueDelivery($excluded);
    dueDelivery($kept);

    expect(array_column(batch(1, [$excluded->id => $excluded->id]), 'endpointId'))->toBe([$kept->id]);
});

it('names the fairness unit of each candidate', function (): void {
    Schema::table('webhook_endpoints', static function (Blueprint $table): void {
        $table->string('project_id')->nullable();
    });
    config()->set('outbound.webhooks.scope_column', 'project_id');
    app()->forgetInstance(DatabaseDeliveryStore::class);
    $organisation = (string) Str::uuid();
    $creator = (int) DB::table('users')->insertGetId(['name' => 'Creator', 'email' => 'creator@example.com', 'password' => 'x']);
    $endpoints = [
        candidateEndpoint(['organisation_id' => $organisation, 'project_id' => 'p1']),
        candidateEndpoint(['project_id' => 'p1', 'created_by' => $creator]),
        candidateEndpoint(['created_by' => $creator]),
        $alone = candidateEndpoint(),
    ];

    foreach ($endpoints as $endpoint) {
        dueDelivery($endpoint);
    }

    expect(array_column(batch(10), 'fairnessKey'))->toEqualCanonicalizing([
        'organisation:'.$organisation,
        'scope:p1',
        'creator:'.$creator,
        'endpoint:'.$alone->id,
    ]);
});

it('decays worker time by its half-life, rounding to the millisecond', function (int $milliseconds, int $secondsLater, int $expected): void {
    $store = app(DatabaseDeliveryStore::class);
    $store->recordWorkerTime('organisation:a', $milliseconds, CarbonImmutable::now());

    expect($store->workerTimeOf(['organisation:a'], CarbonImmutable::now()->addSeconds($secondsLater)))->toBe(['organisation:a' => $expected]);
})->with([
    'now' => [8_000, 0, 8_000],
    'half a half-life' => [1_000, 300, 707],
    'rounding half up' => [3, 600, 2],
    // A clock that went back adds nothing.
    'measured in the future' => [8_000, -60, 8_000],
]);

it('stores the latest worker time of a unit, never below zero', function (): void {
    $store = app(DatabaseDeliveryStore::class);
    $store->recordWorkerTime('organisation:a', 8_000, CarbonImmutable::now()->subMinutes(10));
    $store->recordWorkerTime('organisation:a', 100, CarbonImmutable::now());
    $store->recordWorkerTime('organisation:zero', 0, CarbonImmutable::now());
    $store->recordWorkerTime('organisation:negative', -5, CarbonImmutable::now());

    expect($store->workerTimeOf(['organisation:a', 'organisation:zero', 'organisation:negative'], CarbonImmutable::now()))
        ->toBe(['organisation:a' => 100, 'organisation:zero' => 0, 'organisation:negative' => 0]);
});

it('deletes worker time accounts idle for ten half-lives', function (): void {
    $store = app(DatabaseDeliveryStore::class);
    $store->recordWorkerTime('organisation:idle', 8_000, CarbonImmutable::now()->subMinutes(101));
    $store->recordWorkerTime('organisation:recent', 8_000, CarbonImmutable::now()->subMinutes(99));

    expect($store->deleteIdleWorkerTime(CarbonImmutable::now()))->toBe(1)
        ->and(DB::table('webhook_worker_time')->count())->toBe(1);
});
