<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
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
    'four endpoints without an organisation' => ['endpoint', 4, 1],
    'eight endpoints without an organisation' => ['endpoint', 8, 2],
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

it('halves a unit\'s worker time every ten minutes', function (): void {
    $store = app(DatabaseDeliveryStore::class);
    $store->recordWorkerTime('organisation:a', 8_000, CarbonImmutable::now());

    expect($store->workerTimeOf(['organisation:a', 'organisation:b'], CarbonImmutable::now()->addMinutes(10)))->toBe(['organisation:a' => 4_000, 'organisation:b' => 0])
        ->and($store->workerTimeOf(['organisation:a'], CarbonImmutable::now()->addMinutes(30)))->toBe(['organisation:a' => 1_000]);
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

it('prunes worker time accounts idle for ten half-lives, and keeps them in a dry run', function (): void {
    $store = app(DatabaseDeliveryStore::class);
    $store->recordWorkerTime('organisation:idle', 8_000, CarbonImmutable::now()->subMinutes(101));
    $store->recordWorkerTime('organisation:recent', 8_000, CarbonImmutable::now()->subMinutes(99));

    $this->artisan('outbound:prune-deliveries --dry-run')->assertSuccessful();
    expect(DB::table('webhook_worker_time')->count())->toBe(2);

    $this->artisan('outbound:prune-deliveries')
        ->expectsOutput('Deleted 1 idle webhook worker time accounts.')
        ->assertSuccessful();

    expect($store->workerTimeOf(['organisation:idle', 'organisation:recent'], CarbonImmutable::now()->subMinutes(99)))->toBe(['organisation:idle' => 0, 'organisation:recent' => 8_000]);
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
