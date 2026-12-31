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

/** @return list<DeliveryCandidateData> */
function batch(int $limit, bool $shouldSkipSlow = false): array
{
    return app(DatabaseDeliveryStore::class)->dueCandidates($limit, 10, $shouldSkipSlow);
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

it('leaves out paused endpoints without counting them towards the limit, until the pause ends', function (): void {
    $paused = candidateEndpoint(['organisation_id' => (string) Str::uuid(), 'paused_until' => '2026-11-23 10:00:01']);
    $kept = candidateEndpoint(['organisation_id' => (string) Str::uuid()]);
    dueDelivery($paused, '2026-11-23 08:00:00');
    dueDelivery($kept);

    expect(array_column(batch(1), 'endpointId'))->toBe([$kept->id]);

    CarbonImmutable::setTestNow('2026-11-23 10:00:01');

    expect(array_column(batch(1), 'endpointId'))->toBe([$paused->id]);
});

it('marks endpoints with a strike or no success yet as slow, and leaves them out on request', function (): void {
    $healthy = candidateEndpoint(['organisation_id' => (string) Str::uuid(), 'last_success_at' => '2026-11-23 09:00:00']);
    $new = candidateEndpoint(['organisation_id' => (string) Str::uuid()]);
    $struck = candidateEndpoint(['organisation_id' => (string) Str::uuid(), 'last_success_at' => '2026-11-23 09:00:00', 'slow_strikes' => 2, 'paused_until' => '2026-11-23 08:00:01']);
    $lapsed = candidateEndpoint(['organisation_id' => (string) Str::uuid(), 'last_success_at' => '2026-11-23 09:00:00', 'slow_strikes' => 2, 'paused_until' => '2026-11-23 08:00:00']);

    foreach ([$healthy, $new, $struck, $lapsed] as $endpoint) {
        dueDelivery($endpoint);
    }

    $isSlowByEndpoint = static fn (array $candidates): array => array_column(array_map(static fn (DeliveryCandidateData $candidate): array => [$candidate->endpointId, $candidate->isSlow], $candidates), 1, 0);

    // Two strikes lapse after two full hours, not a second before.
    expect($isSlowByEndpoint(batch(10)))->toEqual([$healthy->id => false, $new->id => true, $struck->id => true, $lapsed->id => false])
        ->and(array_column(batch(10, shouldSkipSlow: true), 'endpointId'))->toEqualCanonicalizing([$healthy->id, $lapsed->id]);
});

it('keeps room for healthy endpoints however many slow ones are due', function (): void {
    foreach (range(1, 3) as $n) {
        dueDelivery(candidateEndpoint(['organisation_id' => (string) Str::uuid()]), '2026-11-23 08:00:00');
    }

    $healthy = candidateEndpoint(['organisation_id' => (string) Str::uuid(), 'last_success_at' => '2026-11-23 09:30:00']);
    dueDelivery($healthy);
    $candidates = batch(2);

    // Two slow endpoints and the healthy one: each lane holds up to the limit.
    expect(array_column($candidates, 'isSlow'))->toEqualCanonicalizing([true, true, false])
        ->and(array_column($candidates, 'endpointId'))->toContain($healthy->id);
});

it('stops the scan once the healthy lane is full', function (): void {
    $healthy = candidateEndpoint(['organisation_id' => (string) Str::uuid(), 'last_success_at' => '2026-11-23 09:00:00']);
    $struck = candidateEndpoint(['organisation_id' => (string) Str::uuid(), 'last_success_at' => '2026-11-23 09:30:00', 'slow_strikes' => 1, 'paused_until' => '2026-11-23 09:59:00']);
    dueDelivery($healthy);
    dueDelivery($struck);

    // The struck endpoint ranks after the healthy one, which fills the lane.
    expect(array_column(batch(1), 'endpointId'))->toBe([$healthy->id])
        ->and(array_column(batch(2), 'endpointId'))->toEqualCanonicalizing([$healthy->id, $struck->id]);
});

it('reads the further endpoints of a unit in one query, each within its free slots', function (): void {
    $organisation = (string) Str::uuid();
    $first = candidateEndpoint(['organisation_id' => $organisation]);
    $narrow = candidateEndpoint(['organisation_id' => $organisation, 'max_concurrency' => 1]);
    $wide = candidateEndpoint(['organisation_id' => $organisation, 'max_concurrency' => 3]);
    $full = candidateEndpoint(['organisation_id' => $organisation, 'max_concurrency' => 1]);
    dueDelivery($first, '2026-11-23 08:00:00');
    dueDelivery($full, '2026-11-23 08:30:00')->forceFill(['claimed_until' => '2026-11-23 10:01:00'])->save();
    dueDelivery($full);

    foreach (range(1, 3) as $n) {
        dueDelivery($narrow);
        dueDelivery($wide);
    }

    DB::enableQueryLog();
    $counts = array_count_values(array_column(batch(10), 'endpointId'));
    $deliveryReads = array_filter(DB::getQueryLog(), static fn (array $query): bool => str_starts_with(str_replace(['"', '`'], '', $query['query']), 'select id, endpoint_id, next_attempt_at'));
    DB::disableQueryLog();

    // One read for the unit's first endpoint, one for all its others.
    expect($counts)->toEqual([$first->id => 1, $narrow->id => 1, $wide->id => 3])
        ->and($deliveryReads)->toHaveCount(2);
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
        // Endpoints with no owner share one unit.
        candidateEndpoint(),
        candidateEndpoint(),
    ];

    foreach ($endpoints as $endpoint) {
        dueDelivery($endpoint);
    }

    expect(array_column(batch(10), 'fairnessKey'))->toEqualCanonicalizing([
        'organisation:'.$organisation,
        'scope:p1',
        'creator:'.$creator,
        'unowned',
        'unowned',
    ]);
});

it('counts the previous window of worker time in proportion to what is left of it', function (int $secondsIntoWindow, int $expected): void {
    $store = app(DatabaseDeliveryStore::class);
    // 10:00:00 starts a window.
    $store->recordWorkerTime('organisation:a', 8_000, CarbonImmutable::parse('2026-11-23 09:55:00'));
    $store->recordWorkerTime('organisation:a', 1_000, CarbonImmutable::parse('2026-11-23 10:00:00'));

    expect($store->workerTimeOf(['organisation:a', 'organisation:b'], CarbonImmutable::parse('2026-11-23 10:00:00')->addSeconds($secondsIntoWindow)))
        ->toBe(['organisation:a' => $expected, 'organisation:b' => 0]);
})->with([
    'at the window start' => [0, 9_000],
    'a quarter in' => [150, 7_000],
    'rounding up' => [598, 1_027],
    'rounding down' => [599, 1_013],
    'a window later' => [600, 1_000],
    'two windows later' => [1_200, 0],
]);

it('adds the worker time of every writer, and skips a send that took no time', function (): void {
    $first = app(DatabaseDeliveryStore::class);
    app()->forgetInstance(DatabaseDeliveryStore::class);
    $second = app(DatabaseDeliveryStore::class);

    expect($first->workerTimeOf(['organisation:a'], CarbonImmutable::now()))->toBe(['organisation:a' => 0]);

    $second->recordWorkerTime('organisation:a', 300, CarbonImmutable::now());
    $first->recordWorkerTime('organisation:a', 200, CarbonImmutable::now());
    $first->recordWorkerTime('organisation:b', 1, CarbonImmutable::now());
    $first->recordWorkerTime('organisation:zero', 0, CarbonImmutable::now());
    $first->recordWorkerTime('organisation:negative', -5, CarbonImmutable::now());

    expect($first->workerTimeOf(['organisation:a', 'organisation:b', 'organisation:zero', 'organisation:negative'], CarbonImmutable::now()))
        ->toBe(['organisation:a' => 500, 'organisation:b' => 1, 'organisation:zero' => 0, 'organisation:negative' => 0])
        ->and(DB::table('webhook_worker_time')->count())->toBe(2);
});

it('deletes a unit\'s window before the previous one on its first write of a new window', function (): void {
    $store = app(DatabaseDeliveryStore::class);
    $store->recordWorkerTime('organisation:a', 100, CarbonImmutable::parse('2026-11-23 09:40:00'));
    $store->recordWorkerTime('organisation:a', 100, CarbonImmutable::parse('2026-11-23 09:50:00'));
    $store->recordWorkerTime('organisation:b', 100, CarbonImmutable::parse('2026-11-23 09:40:00'));
    $store->recordWorkerTime('organisation:a', 100, CarbonImmutable::parse('2026-11-23 10:00:00'));
    $store->recordWorkerTime('organisation:a', 100, CarbonImmutable::parse('2026-11-23 10:05:00'));

    expect(DB::table('webhook_worker_time')->pluck('measured_at')->sort()->values()->all())
        ->toBe(['2026-11-23 09:40:00', '2026-11-23 09:50:00', '2026-11-23 10:00:00']);
});

it('keys a window by its start and the unit, so every worker finds the same row', function (): void {
    // 10:00:00 UTC on 2026-11-23.
    DB::table('webhook_worker_time')->insert(['fairness_key' => hash('sha256', '1795428000|organisation:a'), 'used_milliseconds' => 700, 'measured_at' => '2026-11-23 10:00:00']);

    expect(app(DatabaseDeliveryStore::class)->workerTimeOf(['organisation:a'], CarbonImmutable::now()))->toBe(['organisation:a' => 700]);
});

it('ignores an account written by an earlier version without a window', function (): void {
    DB::table('webhook_worker_time')->insert(['fairness_key' => hash('sha256', 'organisation:a'), 'used_milliseconds' => 8_000, 'measured_at' => '2026-11-23 10:00:00']);

    expect(app(DatabaseDeliveryStore::class)->workerTimeOf(['organisation:a'], CarbonImmutable::now()))->toBe(['organisation:a' => 0]);
});

it('deletes worker time windows no worker reads any more', function (): void {
    $store = app(DatabaseDeliveryStore::class);
    $store->recordWorkerTime('organisation:idle', 8_000, CarbonImmutable::parse('2026-11-23 09:39:59'));
    $store->recordWorkerTime('organisation:recent', 8_000, CarbonImmutable::parse('2026-11-23 09:40:00'));

    expect($store->deleteIdleWorkerTime(CarbonImmutable::now()))->toBe(1)
        ->and(DB::table('webhook_worker_time')->count())->toBe(1);
});
