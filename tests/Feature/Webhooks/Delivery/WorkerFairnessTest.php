<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Qiick\Outbound\Contracts\UserPublicIdResolverContract;
use Qiick\Outbound\Contracts\WebhookSecretResolverContract;
use Qiick\Outbound\Delivery\DatabaseDeliveryStore;
use Qiick\Outbound\Delivery\EndpointDisablePolicy;
use Qiick\Outbound\Delivery\WebhookDeliveryCoordinator;
use Qiick\Outbound\Enums\WebhookDeliveryStatusEnum;
use Qiick\Outbound\Enums\WebhookRetryPresetEnum;
use Qiick\Outbound\Events\WebhookDeliveredEvent;
use Qiick\Outbound\Http\OutboundHttpLimits;
use Qiick\Outbound\Http\PinnedHttpClient;
use Qiick\Outbound\Models\WebhookDelivery;
use Qiick\Outbound\Models\WebhookDeliveryAttempt;
use Qiick\Outbound\Models\WebhookEndpoint;
use Qiick\Outbound\Retry\RetryPolicy;
use Qiick\Outbound\Ssrf\RemoteUrlGuard;
use Qiick\Outbound\Testing\FakeHostResolver;
use Qiick\Outbound\Tests\Support\RecordingTransferHandler;
use Qiick\Outbound\Webhooks\SecretRotator;
use Qiick\Outbound\Webhooks\StandardWebhookSigner;
use Qiick\Outbound\Webhooks\WebhookMessage;

/*
 * Worker time is shared between units (organisation, scope value, endpoint)
 * across scheduler runs: endpoints that never answer cannot keep other units'
 * deliveries waiting run after run. The transport is faked and the worker's
 * clock advances by the time each send would take.
 */

beforeEach(function (): void {
    CarbonImmutable::setTestNow('2026-11-23 10:00:00');
    config()->set('outbound.webhooks.retry_jitter_seconds', 0);
    $this->elapsedNanoseconds = 0;
    $this->longestSendNanoseconds = 0;
    $this->sendStarts = [];
    $this->transfer = new RecordingTransferHandler;
});

afterEach(function (): void {
    CarbonImmutable::setTestNow();
});

/**
 * Fake transport: `silent.example.com` never answers (the send uses its whole
 * timeout), any other host answers 2xx after `$answerNanoseconds`.
 */
function fairnessWorker(object $test, int $answerNanoseconds = 100_000_000): WebhookDeliveryCoordinator
{
    app()->instance(PinnedHttpClient::class, PinnedHttpClient::forTesting(
        new HttpFactory,
        new RemoteUrlGuard(new FakeHostResolver(answers: ['silent.example.com' => ['93.184.216.34'], 'healthy.example.com' => ['93.184.216.35']])),
        app()->make(OutboundHttpLimits::class),
        static fn (): float => 1_000.0,
        function ($request, array $options) use ($test, $answerNanoseconds) {
            $sendBudget = (int) round($options['timeout'] * 1_000_000_000);
            $test->sendStarts[] = [$request->getUri()->getHost(), $test->elapsedNanoseconds];

            // Something the test makes happen while this send is on the wire.
            if (isset($test->duringSend)) {
                ($test->duringSend)($request);
            }
            $test->longestSendNanoseconds = max($test->longestSendNanoseconds, $sendBudget);

            if ($request->getUri()->getHost() === 'silent.example.com' || $sendBudget < $answerNanoseconds) {
                $test->elapsedNanoseconds += $sendBudget;
                $test->transfer->failWithCurlError(28);
            } else {
                $test->elapsedNanoseconds += $answerNanoseconds;
            }

            return ($test->transfer)($request, $options);
        },
    ));

    return new WebhookDeliveryCoordinator(
        app(DatabaseDeliveryStore::class), app(WebhookSecretResolverContract::class), app(StandardWebhookSigner::class),
        app(PinnedHttpClient::class), app(RetryPolicy::class), app(OutboundHttpLimits::class),
        timeoutSeconds: 15, connectTimeoutSeconds: 3, defaultRetryPreset: WebhookRetryPresetEnum::Standard,
        defaultMaxConcurrency: 2, maxResponseBytes: 1_048_576, exceptionHandler: app(ExceptionHandler::class),
        disablePolicy: app(EndpointDisablePolicy::class), events: app(Dispatcher::class),
        userPublicIdResolver: app(UserPublicIdResolverContract::class),
        nanosecondClock: fn (): int => $test->elapsedNanoseconds,
    );
}

/** @param array<string, mixed> $attributes */
function fairnessEndpoint(array $attributes, string $eventType): WebhookEndpoint
{
    $endpoint = (new WebhookEndpoint)->forceFill($attributes);
    $endpoint->save();
    $endpoint->subscriptions()->create(['event_type' => $eventType]);
    app(SecretRotator::class)->issue($endpoint);

    return $endpoint;
}

function fairnessMessage(string $id, string $type = 'invoice.paid'): WebhookMessage
{
    return new WebhookMessage($id, $type, new DateTimeImmutable('2026-11-23 09:59:00', new DateTimeZone('UTC')), ['a' => 1]);
}

/** Run the worker as the README schedules it, once a minute, until the delivery is sent. */
function runsUntilDelivered(WebhookDeliveryCoordinator $worker, string $eventId, int $maxRuns = 10): ?int
{
    foreach (range(1, $maxRuns) as $run) {
        $worker->work(200, 60);

        if (WebhookDelivery::query()->where('event_id', $eventId)->value('status') === WebhookDeliveryStatusEnum::Delivered) {
            return $run;
        }

        CarbonImmutable::setTestNow(CarbonImmutable::now()->addMinute());
    }

    return null;
}

it('delivers for another tenant while silent endpoints of other tenants hold older backlogs', function (string $unit, int $silentUnits, int $expectedRun): void {
    if ($unit === 'scope') {
        Schema::table('webhook_endpoints', static function (Blueprint $table): void {
            $table->string('project_id')->nullable();
        });
        config()->set('outbound.webhooks.scope_column', 'project_id');
        app()->forgetInstance(DatabaseDeliveryStore::class);
        app()->forgetInstance(WebhookDeliveryCoordinator::class);
    }

    $worker = fairnessWorker($this);
    $coordinator = app(WebhookDeliveryCoordinator::class);

    foreach (range(1, $silentUnits) as $n) {
        $organisation = $unit === 'organisation' ? (string) Str::uuid() : null;
        fairnessEndpoint(['organisation_id' => $organisation, 'url' => "https://silent.example.com/{$n}", ...($unit === 'scope' ? ['project_id' => 'busy'] : [])], 'invoice.paid');

        foreach (range(1, 20) as $m) {
            $coordinator->dispatch(fairnessMessage("msg_{$n}_{$m}"), scope: $unit === 'scope' ? 'busy' : null, organisationId: $organisation);
        }
    }

    WebhookDelivery::query()->update(['next_attempt_at' => '2026-11-23 09:00:00']);
    $quiet = $unit === 'organisation' ? (string) Str::uuid() : null;
    fairnessEndpoint(['organisation_id' => $quiet, 'url' => 'https://healthy.example.com/hook', ...($unit === 'scope' ? ['project_id' => 'quiet'] : [])], 'invoice.voided');
    $coordinator->dispatch(fairnessMessage('msg_quiet', 'invoice.voided'), scope: $unit === 'scope' ? 'quiet' : null, organisationId: $quiet);

    expect(runsUntilDelivered($worker, 'msg_quiet'))->toBe($expectedRun);
})->with([
    'four organisations' => ['organisation', 4, 1],
    'eight organisations, from the second run on' => ['organisation', 8, 2],
    // Endpoints with no owner share one unit with the quiet endpoint, so it
    // waits behind their older deliveries until their pauses grow.
    'four endpoints without an owner' => ['endpoint', 4, 4],
    'eight endpoints without an owner' => ['endpoint', 8, 8],
    'eight endpoints of one scope value' => ['scope', 8, 1],
]);

it('keeps a unit that used much worker time behind the others in the next run', function (): void {
    $worker = fairnessWorker($this);
    $coordinator = app(WebhookDeliveryCoordinator::class);
    $slow = (string) Str::uuid();
    $healthy = (string) Str::uuid();
    fairnessEndpoint(['organisation_id' => $slow, 'url' => 'https://silent.example.com/1'], 'invoice.paid');
    fairnessEndpoint(['organisation_id' => $healthy, 'url' => 'https://healthy.example.com/1'], 'invoice.voided');
    $coordinator->dispatch(fairnessMessage('msg_slow_1'), organisationId: $slow);
    $coordinator->dispatch(fairnessMessage('msg_healthy_1', 'invoice.voided'), organisationId: $healthy);
    $worker->work(200, 60);

    // Both due again, the slow organisation's delivery older.
    $coordinator->dispatch(fairnessMessage('msg_healthy_2', 'invoice.voided'), organisationId: $healthy);
    $coordinator->dispatch(fairnessMessage('msg_slow_2'), organisationId: $slow);
    WebhookDelivery::query()->where('status', WebhookDeliveryStatusEnum::Pending)->update(['next_attempt_at' => '2026-11-23 09:00:00']);
    WebhookDelivery::query()->where('event_id', 'msg_healthy_2')->update(['next_attempt_at' => '2026-11-23 09:30:00']);
    CarbonImmutable::setTestNow(CarbonImmutable::now()->addMinute());
    $this->transfer->requests = [];
    $worker->work(200, 60);

    expect($this->transfer->requests[0]->getUri()->getHost())->toBe('healthy.example.com');
});

it('caps each send of a shared run at a sixth of the budget and starts none it cannot finish', function (): void {
    $worker = fairnessWorker($this, answerNanoseconds: 9_000_000_000);
    $coordinator = app(WebhookDeliveryCoordinator::class);

    foreach (['first', 'second'] as $name) {
        $organisation = (string) Str::uuid();
        fairnessEndpoint(['organisation_id' => $organisation, 'url' => "https://healthy.example.com/{$name}", 'max_concurrency' => 10], 'invoice.paid');

        foreach (range(1, 5) as $m) {
            $coordinator->dispatch(fairnessMessage("msg_{$name}_{$m}"), organisationId: $organisation);
        }
    }

    // Six 9-second sends fit in 60 seconds; a seventh would get 6 of its 10.
    expect($worker->work(200, 60))->toBe(6)
        ->and($this->elapsedNanoseconds)->toBe(54_000_000_000)
        ->and(WebhookDeliveryAttempt::query()->where('error_code', 'timeout')->count())->toBe(0)
        ->and($this->longestSendNanoseconds)->toBeLessThanOrEqual(10_000_000_000);
});

it('prunes worker time windows no worker reads any more, and keeps them in a dry run', function (): void {
    $store = app(DatabaseDeliveryStore::class);
    // The windows of 09:30 and 09:50; at 10:00 only 09:50 is still read.
    $store->recordWorkerTime('organisation:idle', 8_000, CarbonImmutable::now()->subMinutes(21));
    $store->recordWorkerTime('organisation:recent', 8_000, CarbonImmutable::now()->subMinutes(10));

    $this->artisan('outbound:prune-deliveries --dry-run')->assertSuccessful();
    expect(DB::table('webhook_worker_time')->count())->toBe(2);

    $this->artisan('outbound:prune-deliveries')
        ->expectsOutput('Deleted 1 idle webhook worker time accounts.')
        ->assertSuccessful();

    expect($store->workerTimeOf(['organisation:idle', 'organisation:recent'], CarbonImmutable::now()))->toBe(['organisation:idle' => 0, 'organisation:recent' => 8_000]);
});

it('keeps a unit with at least --limit silent endpoints from filling the batch', function (string $unit): void {
    if ($unit === 'scope') {
        Schema::table('webhook_endpoints', static function (Blueprint $table): void {
            $table->string('project_id')->nullable();
        });
        config()->set('outbound.webhooks.scope_column', 'project_id');
        app()->forgetInstance(DatabaseDeliveryStore::class);
        app()->forgetInstance(WebhookDeliveryCoordinator::class);
    }

    $worker = fairnessWorker($this);
    $coordinator = app(WebhookDeliveryCoordinator::class);

    // Without a scope value, one account created every silent endpoint.
    $creator = (int) DB::table('users')->insertGetId(['name' => 'Creator', 'email' => 'creator@example.com', 'password' => 'x']);

    foreach (range(1, 20) as $n) {
        fairnessEndpoint(['url' => "https://silent.example.com/{$n}", ...($unit === 'scope' ? ['project_id' => 'busy'] : ['created_by' => $creator])], 'invoice.paid');
    }

    foreach (range(1, 3) as $m) {
        $coordinator->dispatch(fairnessMessage("msg_{$m}"), scope: $unit === 'scope' ? 'busy' : null);
    }

    WebhookDelivery::query()->update(['next_attempt_at' => '2026-11-23 09:00:00']);
    fairnessEndpoint(['url' => 'https://healthy.example.com/hook', ...($unit === 'scope' ? ['project_id' => 'quiet'] : [])], 'invoice.voided');
    $coordinator->dispatch(fairnessMessage('msg_quiet', 'invoice.voided'), scope: $unit === 'scope' ? 'quiet' : null);

    // A limit of 20 equals the silent endpoint count.
    $worker->work(20, 60);

    expect(WebhookDelivery::query()->where('event_id', 'msg_quiet')->value('status'))->toBe(WebhookDeliveryStatusEnum::Delivered);
})->with(['one scope value' => ['scope'], 'endpoints of one creator without organisation or scope' => ['endpoint']]);

it('keeps another tenant\'s throughput while one organisation\'s endpoints stay silent', function (int $silentEndpoints): void {
    $worker = fairnessWorker($this);
    $coordinator = app(WebhookDeliveryCoordinator::class);
    $slow = (string) Str::uuid();

    foreach (range(1, $silentEndpoints) as $n) {
        fairnessEndpoint(['organisation_id' => $slow, 'url' => "https://silent.example.com/{$n}"], 'invoice.paid');
    }

    foreach (range(1, 40) as $m) {
        $silentEndpoints > 0 && $coordinator->dispatch(fairnessMessage("msg_{$m}"), organisationId: $slow);
    }

    WebhookDelivery::query()->update(['next_attempt_at' => '2026-11-23 09:00:00']);
    $healthy = (string) Str::uuid();
    fairnessEndpoint(['organisation_id' => $healthy, 'url' => 'https://healthy.example.com/hook'], 'invoice.voided');
    $dispatched = 0;
    $pendingSteps = 1;

    // Five minutes of the README schedule: a run every five seconds unless
    // the previous one is still going; ten healthy events every five seconds.
    for ($wallSeconds = 0; $wallSeconds < 300;) {
        foreach (range(1, 10 * $pendingSteps) as $m) {
            $coordinator->dispatch(fairnessMessage('msg_healthy_'.++$dispatched, 'invoice.voided'), organisationId: $healthy);
        }

        $startedAt = $this->elapsedNanoseconds;
        $worker->work(200, 60);
        $pendingSteps = max(1, (int) ceil(($this->elapsedNanoseconds - $startedAt) / 5_000_000_000));
        $wallSeconds += 5 * $pendingSteps;
        CarbonImmutable::setTestNow(CarbonImmutable::now()->addSeconds(5 * $pendingSteps));
    }

    $delivered = WebhookDelivery::query()->where('organisation_id', $healthy)->where('status', WebhookDeliveryStatusEnum::Delivered)->count();

    // Without silent endpoints every event is delivered in its run.
    expect($delivered)->toBeGreaterThanOrEqual((int) ($dispatched * 0.9));
})->with(['no silent endpoint' => [0], 'one silent endpoint' => [1], 'six silent endpoints' => [6]]);

it('keeps delivering to a tenant\'s healthy endpoint while another of its receivers is down', function (bool $hasOtherTenant): void {
    $worker = fairnessWorker($this);
    $coordinator = app(WebhookDeliveryCoordinator::class);
    $tenant = (string) Str::uuid();
    $other = (string) Str::uuid();
    fairnessEndpoint(['organisation_id' => $tenant, 'url' => 'https://silent.example.com/down'], 'invoice.paid');
    fairnessEndpoint(['organisation_id' => $tenant, 'url' => 'https://healthy.example.com/up'], 'invoice.voided');
    fairnessEndpoint(['organisation_id' => $other, 'url' => 'https://healthy.example.com/other'], 'invoice.voided');
    $dispatched = 0;
    $pendingSteps = 1;

    // Five minutes of the README schedule, one event to each endpoint every five seconds.
    for ($wallSeconds = 0; $wallSeconds < 300;) {
        foreach (range(1, $pendingSteps) as $step) {
            $dispatched++;
            $coordinator->dispatch(fairnessMessage("msg_down_{$dispatched}"), organisationId: $tenant);
            $coordinator->dispatch(fairnessMessage("msg_up_{$dispatched}", 'invoice.voided'), organisationId: $tenant);
            $hasOtherTenant && $coordinator->dispatch(fairnessMessage("msg_other_{$dispatched}", 'invoice.voided'), organisationId: $other);
        }

        $startedAt = $this->elapsedNanoseconds;
        $worker->work(200, 60);
        $pendingSteps = max(1, (int) ceil(($this->elapsedNanoseconds - $startedAt) / 5_000_000_000));
        $wallSeconds += 5 * $pendingSteps;
        CarbonImmutable::setTestNow(CarbonImmutable::now()->addSeconds(5 * $pendingSteps));
    }

    $delivered = static fn (string $prefix): int => WebhookDelivery::query()->where('event_id', 'like', $prefix.'%')->where('status', WebhookDeliveryStatusEnum::Delivered)->count();

    expect($delivered('msg_up_'))->toBeGreaterThanOrEqual((int) ($dispatched * 0.9))
        ->and($delivered('msg_other_'))->toBeGreaterThanOrEqual($hasOtherTenant ? (int) ($dispatched * 0.9) : 0);
})->with(['the tenant alone' => [false], 'beside another tenant' => [true]]);

it('weighs worker time from earlier runs the same as time used in this run', function (): void {
    $worker = fairnessWorker($this, answerNanoseconds: 1_000_000_000);
    $coordinator = app(WebhookDeliveryCoordinator::class);
    $slow = (string) Str::uuid();
    $busy = (string) Str::uuid();
    fairnessEndpoint(['organisation_id' => $slow, 'url' => 'https://silent.example.com/1'], 'invoice.paid');
    fairnessEndpoint(['organisation_id' => $busy, 'url' => 'https://healthy.example.com/1', 'max_concurrency' => 10], 'invoice.voided');
    app(DatabaseDeliveryStore::class)->recordWorkerTime('organisation:'.$slow, 9_000, CarbonImmutable::now());
    $coordinator->dispatch(fairnessMessage('msg_slow'), organisationId: $slow);
    WebhookDelivery::query()->update(['next_attempt_at' => '2026-11-23 09:00:00']);

    foreach (range(1, 3) as $m) {
        $coordinator->dispatch(fairnessMessage("msg_busy_{$m}", 'invoice.voided'), organisationId: $busy);
    }

    $worker->work(200, 60);

    // Three one-second sends stay below the nine seconds the slow organisation used before.
    expect(array_map(static fn ($request): string => $request->getHeaderLine('webhook-id'), $this->transfer->requests))
        ->toBe(['msg_busy_1', 'msg_busy_2', 'msg_busy_3', 'msg_slow']);
});

it('treats a run as shared once it has seen two units, also across batches', function (): void {
    $worker = fairnessWorker($this);
    $coordinator = app(WebhookDeliveryCoordinator::class);
    $first = (string) Str::uuid();
    $second = (string) Str::uuid();
    fairnessEndpoint(['organisation_id' => $first, 'url' => 'https://healthy.example.com/first'], 'invoice.voided');
    fairnessEndpoint(['organisation_id' => $second, 'url' => 'https://silent.example.com/second'], 'invoice.paid');
    $coordinator->dispatch(fairnessMessage('msg_first', 'invoice.voided'), organisationId: $first);
    $coordinator->dispatch(fairnessMessage('msg_second'), organisationId: $second);
    WebhookDelivery::query()->where('event_id', 'msg_second')->update(['next_attempt_at' => '2026-11-23 10:00:30']);

    // The second organisation's delivery becomes due during the first send,
    // so the run's second batch holds only that organisation.
    Event::listen(WebhookDeliveredEvent::class, static function (): void {
        CarbonImmutable::setTestNow(CarbonImmutable::now()->addMinute());
    });

    // The first send had the run to itself; the second gets the shared share.
    expect($worker->work(200, 60))->toBe(2)
        ->and(array_column($this->transfer->transportOptions, 'timeout'))->toEqual([15, 10]);
});

it('lets healthy work go first for four times as long as a slow-lane send took', function (): void {
    $worker = fairnessWorker($this, answerNanoseconds: 1_000_000_000);
    $coordinator = app(WebhookDeliveryCoordinator::class);
    $slow = (string) Str::uuid();
    $healthy = (string) Str::uuid();
    // Two new endpoints that never answer: the second is tried once the lane opens again.
    fairnessEndpoint(['organisation_id' => $slow, 'url' => 'https://silent.example.com/1'], 'invoice.paid');
    fairnessEndpoint(['organisation_id' => $slow, 'url' => 'https://silent.example.com/2'], 'invoice.paid');
    fairnessEndpoint(['organisation_id' => $healthy, 'url' => 'https://healthy.example.com/1', 'max_concurrency' => 100, 'last_success_at' => '2026-11-23 09:00:00'], 'invoice.voided');
    $coordinator->dispatch(fairnessMessage('msg_slow'), organisationId: $slow);
    WebhookDelivery::query()->update(['next_attempt_at' => '2026-11-23 09:00:00']);

    foreach (range(1, 90) as $m) {
        $coordinator->dispatch(fairnessMessage("msg_healthy_{$m}", 'invoice.voided'), organisationId: $healthy);
    }

    $worker->work(200, 120);
    $silentStarts = array_values(array_filter($this->sendStarts, static fn (array $start): bool => $start[0] === 'silent.example.com'));

    // 15 s for the first silent send, then 60 one-second healthy sends.
    expect(array_column($silentStarts, 1))->toBe([0, 75_000_000_000])
        ->and(count(array_filter(array_slice($this->sendStarts, 1, 60), static fn (array $start): bool => $start[0] === 'healthy.example.com')))->toBe(60)
        ->and(app(DatabaseDeliveryStore::class)->slowLaneOpensAt()?->format('H:i:s'))->toBe('10:02:30');
});

it('keeps the slow lane closed in the next run, and runs it freely without healthy work', function (bool $hasHealthyWork, string $expectedFirstHost): void {
    $worker = fairnessWorker($this);
    $coordinator = app(WebhookDeliveryCoordinator::class);
    $slow = (string) Str::uuid();
    $healthy = (string) Str::uuid();
    fairnessEndpoint(['organisation_id' => $slow, 'url' => 'https://silent.example.com/1'], 'invoice.paid');
    fairnessEndpoint(['organisation_id' => $healthy, 'url' => 'https://healthy.example.com/1', 'last_success_at' => '2026-11-23 09:00:00'], 'invoice.voided');
    $coordinator->dispatch(fairnessMessage('msg_slow'), organisationId: $slow);
    WebhookDelivery::query()->update(['next_attempt_at' => '2026-11-23 09:00:00']);
    $hasHealthyWork && $coordinator->dispatch(fairnessMessage('msg_healthy', 'invoice.voided'), organisationId: $healthy);
    // Another worker's slow-lane send closed it until 10:00:01.
    app(DatabaseDeliveryStore::class)->closeSlowLaneUntil(CarbonImmutable::parse('2026-11-23 10:00:01'));

    $worker->work(200, 60);

    expect($this->sendStarts[0][0])->toBe($expectedFirstHost);
})->with([
    'with healthy work' => [true, 'healthy.example.com'],
    'without healthy work' => [false, 'silent.example.com'],
]);

it('gives the endpoints without an owner one share between them', function (): void {
    $worker = fairnessWorker($this);
    $coordinator = app(WebhookDeliveryCoordinator::class);

    foreach (range(1, 200) as $n) {
        fairnessEndpoint(['url' => "https://silent.example.com/{$n}"], 'invoice.paid');
    }

    $coordinator->dispatch(fairnessMessage('msg_unowned'));
    WebhookDelivery::query()->update(['next_attempt_at' => '2026-11-23 09:00:00']);
    $tenant = (string) Str::uuid();
    fairnessEndpoint(['organisation_id' => $tenant, 'url' => 'https://healthy.example.com/hook'], 'invoice.voided');
    $coordinator->dispatch(fairnessMessage('msg_tenant', 'invoice.voided'), organisationId: $tenant);

    $worker->work(200, 60);

    expect(WebhookDelivery::query()->where('event_id', 'msg_tenant')->value('status'))->toBe(WebhookDeliveryStatusEnum::Delivered);
});

it('costs a dead endpoint a few sends, not one per run, beside its unit\'s healthy endpoint', function (): void {
    $worker = fairnessWorker($this);
    $coordinator = app(WebhookDeliveryCoordinator::class);
    $tenant = (string) Str::uuid();
    fairnessEndpoint(['organisation_id' => $tenant, 'url' => 'https://silent.example.com/down'], 'invoice.paid');
    fairnessEndpoint(['organisation_id' => $tenant, 'url' => 'https://healthy.example.com/up'], 'invoice.voided');

    // Ten minutes of the README schedule, one event to each endpoint every five seconds.
    for ($run = 1; $run <= 120; $run++) {
        $coordinator->dispatch(fairnessMessage("msg_down_{$run}"), organisationId: $tenant);
        $coordinator->dispatch(fairnessMessage("msg_up_{$run}", 'invoice.voided'), organisationId: $tenant);
        $worker->work(200, 60);
        CarbonImmutable::setTestNow(CarbonImmutable::now()->addSeconds(5));
    }

    // Pauses of 30 s, 1, 2 and 4 min fit in ten minutes.
    expect(count(array_filter($this->sendStarts, static fn (array $start): bool => $start[0] === 'silent.example.com')))->toBeLessThanOrEqual(5)
        ->and(WebhookDelivery::query()->where('event_id', 'like', 'msg_up_%')->where('status', WebhookDeliveryStatusEnum::Delivered)->count())->toBe(120);
});

it('sends nothing to the slow lane with --skip-slow, and still delivers the rest', function (): void {
    $worker = fairnessWorker($this);
    $coordinator = app(WebhookDeliveryCoordinator::class);
    $struck = (string) Str::uuid();
    $healthy = (string) Str::uuid();
    fairnessEndpoint(['organisation_id' => $struck, 'url' => 'https://healthy.example.com/struck', 'slow_strikes' => 1, 'paused_until' => '2026-11-23 09:59:00', 'last_success_at' => '2026-11-23 09:00:00'], 'invoice.paid');
    fairnessEndpoint(['organisation_id' => $healthy, 'url' => 'https://healthy.example.com/ok', 'last_success_at' => '2026-11-23 09:00:00'], 'invoice.voided');
    $coordinator->dispatch(fairnessMessage('msg_struck'), organisationId: $struck);
    $coordinator->dispatch(fairnessMessage('msg_ok', 'invoice.voided'), organisationId: $healthy);

    expect($worker->work(200, 60, shouldSkipSlow: true))->toBe(1)
        ->and(WebhookDelivery::query()->where('event_id', 'msg_ok')->value('status'))->toBe(WebhookDeliveryStatusEnum::Delivered)
        ->and(WebhookDelivery::query()->where('event_id', 'msg_struck')->value('attempts_count'))->toBe(0);

    app()->forgetInstance(WebhookDeliveryCoordinator::class);
    $this->artisan('outbound:work-deliveries --skip-slow')->expectsOutput('Sent 0 webhook delivery attempt(s).')->assertSuccessful();
    $this->artisan('outbound:work-deliveries')->expectsOutput('Sent 1 webhook delivery attempt(s).')->assertSuccessful();
});

it('gives a --skip-slow worker its own overlap lock in the schedule', function (): void {
    $schedule = app(Schedule::class);

    expect($schedule->command('outbound:work-deliveries --limit=200 --max-seconds=60 --skip-slow')->withoutOverlapping(5)->mutexName())
        ->not->toBe($schedule->command('outbound:work-deliveries --limit=200 --max-seconds=60')->withoutOverlapping(5)->mutexName());
});

it('ends an endpoint\'s pause with a manual redelivery, keeping its strikes', function (): void {
    $worker = fairnessWorker($this);
    $coordinator = app(WebhookDeliveryCoordinator::class);
    $endpoint = fairnessEndpoint(['url' => 'https://healthy.example.com/fixed', 'slow_strikes' => 3, 'paused_until' => '2026-11-23 10:30:00'], 'invoice.paid');
    [$delivery] = $coordinator->dispatch(fairnessMessage('msg_fixed'))->all();

    expect($worker->work(200, 60))->toBe(0)
        ->and($coordinator->redeliver($delivery))->toBeTrue()
        ->and($endpoint->refresh()->paused_until?->format('H:i:s'))->toBe('10:00:00')
        ->and($endpoint->slow_strikes)->toBe(3)
        ->and($worker->work(200, 60))->toBe(1);
});

it('ends a batch once a unit with less time has run out, in either lane', function (bool $isProven): void {
    $worker = fairnessWorker($this);
    $coordinator = app(WebhookDeliveryCoordinator::class);
    $narrow = (string) Str::uuid();
    $wide = (string) Str::uuid();
    $proven = $isProven ? ['last_success_at' => '2026-11-23 09:00:00'] : [];
    // One candidate per batch for the narrow unit, three for the wide one.
    fairnessEndpoint(['organisation_id' => $narrow, 'url' => 'https://healthy.example.com/narrow', 'max_concurrency' => 1, ...$proven], 'invoice.paid');
    fairnessEndpoint(['organisation_id' => $wide, 'url' => 'https://healthy.example.com/wide', 'max_concurrency' => 10, ...$proven], 'invoice.voided');

    foreach (range(1, 3) as $m) {
        $coordinator->dispatch(fairnessMessage("msg_narrow_{$m}"), organisationId: $narrow);
        $coordinator->dispatch(fairnessMessage("msg_wide_{$m}", 'invoice.voided'), organisationId: $wide);
    }

    // The narrow unit's deliveries are older; the wide one already used as
    // much time as one send takes.
    WebhookDelivery::query()->where('organisation_id', $narrow)->update(['next_attempt_at' => '2026-11-23 09:00:00']);
    app(DatabaseDeliveryStore::class)->recordWorkerTime('organisation:'.$wide, 100, CarbonImmutable::now());

    $worker->work(200, 60);

    expect(array_map(static fn ($request): string => $request->getHeaderLine('webhook-id'), $this->transfer->requests))
        ->toBe(['msg_narrow_1', 'msg_wide_1', 'msg_narrow_2', 'msg_wide_2', 'msg_narrow_3', 'msg_wide_3']);
})->with(['healthy endpoints' => [true], 'endpoints in the slow lane' => [false]]);

it('lets healthy work that becomes due during a slow-lane send go next', function (): void {
    $worker = fairnessWorker($this);
    $coordinator = app(WebhookDeliveryCoordinator::class);
    $healthy = (string) Str::uuid();
    fairnessEndpoint(['organisation_id' => $healthy, 'url' => 'https://healthy.example.com/1', 'last_success_at' => '2026-11-23 09:00:00'], 'invoice.voided');

    foreach (range(1, 3) as $n) {
        $organisation = (string) Str::uuid();
        fairnessEndpoint(['organisation_id' => $organisation, 'url' => "https://silent.example.com/{$n}"], 'invoice.paid');
        $coordinator->dispatch(fairnessMessage("msg_slow_{$n}"), organisationId: $organisation);
    }

    // The healthy event arrives while the first slow send is on the wire.
    $this->duringSend = function () use ($coordinator, $healthy): void {
        $this->duringSend = null;
        $coordinator->dispatch(fairnessMessage('msg_healthy', 'invoice.voided'), organisationId: $healthy);
    };

    $worker->work(200, 60);

    // It waits for that one send (10 s), not for the batch.
    expect(array_column($this->sendStarts, 0))->toBe(['silent.example.com', 'healthy.example.com', 'silent.example.com', 'silent.example.com'])
        ->and($this->sendStarts[1][1])->toBe(10_000_000_000);
});

it('ends a batch of slow-lane sends only after a slow one', function (int $answerNanoseconds, array $expectedOrder): void {
    $worker = fairnessWorker($this, answerNanoseconds: $answerNanoseconds);
    $coordinator = app(WebhookDeliveryCoordinator::class);
    $healthy = (string) Str::uuid();
    fairnessEndpoint(['organisation_id' => $healthy, 'url' => 'https://healthy.example.com/proven', 'last_success_at' => '2026-11-23 09:00:00'], 'invoice.voided');

    foreach (range(1, 2) as $n) {
        $organisation = (string) Str::uuid();
        fairnessEndpoint(['organisation_id' => $organisation, 'url' => "https://healthy.example.com/new{$n}"], 'invoice.paid');
        $coordinator->dispatch(fairnessMessage("msg_new_{$n}"), organisationId: $organisation);
    }

    $this->duringSend = function () use ($coordinator, $healthy): void {
        $this->duringSend = null;
        $coordinator->dispatch(fairnessMessage('msg_proven', 'invoice.voided'), organisationId: $healthy);
    };

    $worker->work(200, 60);

    expect(array_map(static fn ($request): string => $request->getHeaderLine('webhook-id'), $this->transfer->requests))->toBe($expectedOrder);
})->with([
    'a 2 s answer' => [2_000_000_000, ['msg_new_1', 'msg_proven', 'msg_new_2']],
    // A faster answer keeps the batch: the proven endpoint comes after both.
    'a faster answer' => [1_999_000_000, ['msg_new_1', 'msg_new_2', 'msg_proven']],
]);
