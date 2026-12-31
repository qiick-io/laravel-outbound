<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Qiick\Outbound\Delivery\DatabaseDeliveryStore;
use Qiick\Outbound\Enums\WebhookAttemptStatusEnum;
use Qiick\Outbound\Enums\WebhookDeliveryStatusEnum;
use Qiick\Outbound\Models\WebhookDelivery;
use Qiick\Outbound\Models\WebhookEndpoint;

/*
 * An endpoint's slow standing, as the store records it with each attempt:
 * a slow attempt strikes it, a timeout also pauses it, and strikes lapse
 * with time only.
 */

beforeEach(function (): void {
    CarbonImmutable::setTestNow('2026-11-23 10:00:00');
});

afterEach(function (): void {
    CarbonImmutable::setTestNow();
});

/** @param array<string, mixed> $attributes */
function standingEndpoint(array $attributes = []): WebhookEndpoint
{
    $endpoint = (new WebhookEndpoint)->forceFill(['url' => 'https://hooks.example.com/receive', 'max_concurrency' => 50, ...$attributes]);
    $endpoint->save();

    return $endpoint;
}

/**
 * Claim a fresh due delivery of the endpoint and record one attempt for it,
 * started at `$attemptedAt` (now by default).
 */
function recordStandingAttempt(WebhookEndpoint $endpoint, ?string $errorCode, int $durationMilliseconds, WebhookAttemptStatusEnum $status = WebhookAttemptStatusEnum::Failed, ?CarbonImmutable $attemptedAt = null): bool
{
    $delivery = $endpoint->deliveries()->make([
        'event_id' => 'msg_'.Str::random(12),
        'event_type' => 'invoice.paid',
        'occurred_at' => now(),
        'payload_version' => '1',
        'max_attempts' => 10,
    ])->usePayload('{}')->forceFill([
        'next_attempt_at' => now(),
        'organisation_id' => $endpoint->organisation_id,
        'payload_expires_at' => now()->addDays(30),
    ]);
    $delivery->save();
    $store = app(DatabaseDeliveryStore::class);
    // A paused endpoint cannot be claimed, so lease the row directly.
    $delivery->forceFill(['claimed_until' => now()->addMinute()])->save();
    $attemptedAt ??= CarbonImmutable::now('UTC');
    $isSuccess = $status === WebhookAttemptStatusEnum::Delivered;

    return $store->recordAttempt(
        $delivery,
        ['attempt' => 1, 'webhook_timestamp' => $attemptedAt->getTimestamp(), 'signature_schemes' => 'v1', 'attempted_at' => $attemptedAt,
            'status' => $status, 'error_code' => $errorCode, 'duration_ms' => $durationMilliseconds],
        $isSuccess ? ['status' => WebhookDeliveryStatusEnum::Delivered, 'next_attempt_at' => null] : ['next_attempt_at' => $attemptedAt->addMinute()],
        $isSuccess,
        $status !== WebhookAttemptStatusEnum::Refused,
    );
}

/** @return array{int, string|null} the strikes and the pause */
function standingOf(WebhookEndpoint $endpoint): array
{
    $endpoint->refresh();

    return [$endpoint->slow_strikes, $endpoint->paused_until?->format('H:i:s')];
}

it('pauses a timed-out endpoint for 30 seconds, doubling with each strike up to 32 minutes', function (): void {
    $endpoint = standingEndpoint();
    $pauses = [];

    foreach (range(1, 8) as $timeout) {
        recordStandingAttempt($endpoint, 'timeout', 10_000);
        $pausedUntil = $endpoint->refresh()->paused_until;
        $pauses[] = [$endpoint->slow_strikes, (int) CarbonImmutable::now()->diffInSeconds($pausedUntil)];
        CarbonImmutable::setTestNow($pausedUntil);
    }

    expect($pauses)->toBe([[1, 30], [2, 60], [3, 120], [4, 240], [5, 480], [6, 960], [7, 1_920], [7, 1_920]]);
});

it('strikes a slow answer without pausing, and leaves a fast one unrecorded', function (int $durationMilliseconds, WebhookAttemptStatusEnum $status, array $expected): void {
    $endpoint = standingEndpoint();
    recordStandingAttempt($endpoint, $status === WebhookAttemptStatusEnum::Delivered ? null : 'http_status', $durationMilliseconds, $status);

    expect(standingOf($endpoint))->toBe($expected);
})->with([
    'a slow success' => [2_000, WebhookAttemptStatusEnum::Delivered, [1, '10:00:00']],
    'a slow failure' => [9_000, WebhookAttemptStatusEnum::Failed, [1, '10:00:00']],
    'a fast success' => [1_999, WebhookAttemptStatusEnum::Delivered, [0, null]],
    'a fast failure' => [1_999, WebhookAttemptStatusEnum::Failed, [0, null]],
]);

it('keeps the strikes through a fast success', function (): void {
    $endpoint = standingEndpoint(['slow_strikes' => 3, 'paused_until' => '2026-11-23 09:59:00']);
    recordStandingAttempt($endpoint, null, 100, WebhookAttemptStatusEnum::Delivered);

    expect(standingOf($endpoint))->toBe([3, '09:59:00']);
});

it('pauses after a slow address resolution, but not after a fast one', function (int $durationMilliseconds, array $expected): void {
    $endpoint = standingEndpoint();
    recordStandingAttempt($endpoint, 'dns', $durationMilliseconds, WebhookAttemptStatusEnum::Refused);

    expect(standingOf($endpoint))->toBe($expected);
})->with([
    'slow' => [2_000, [1, '10:00:30']],
    'fast' => [1_999, [0, null]],
]);

it('lets strikes lapse one for each full hour since the last pause', function (string $pausedUntil, array $expected): void {
    $endpoint = standingEndpoint(['slow_strikes' => 3, 'paused_until' => $pausedUntil]);
    recordStandingAttempt($endpoint, 'timeout', 10_000);

    expect(standingOf($endpoint))->toBe($expected);
})->with([
    // Three strikes less two lapsed, plus this one.
    'two hours' => ['2026-11-23 08:00:00', [2, '10:01:00']],
    'a second short of two hours' => ['2026-11-23 08:00:01', [3, '10:02:00']],
    'all lapsed' => ['2026-11-23 06:00:00', [1, '10:00:30']],
]);

it('adds no strike for an attempt that started before the stored pause ends', function (): void {
    $endpoint = standingEndpoint(['slow_strikes' => 1, 'paused_until' => '2026-11-23 10:00:30']);

    recordStandingAttempt($endpoint, 'timeout', 10_000, attemptedAt: CarbonImmutable::parse('2026-11-23 10:00:29'));
    expect(standingOf($endpoint))->toBe([1, '10:00:30']);

    recordStandingAttempt($endpoint, 'timeout', 10_000, attemptedAt: CarbonImmutable::parse('2026-11-23 10:00:30'));
    expect(standingOf($endpoint))->toBe([2, '10:01:00']);
});

it('refuses to lease a delivery of a paused endpoint, and keeps its attempts', function (): void {
    $endpoint = standingEndpoint(['paused_until' => '2026-11-23 10:00:01']);
    $delivery = $endpoint->deliveries()->make([
        'event_id' => 'msg_paused', 'event_type' => 'invoice.paid', 'occurred_at' => now(), 'payload_version' => '1', 'max_attempts' => 10,
    ])->usePayload('{}')->forceFill(['next_attempt_at' => now(), 'payload_expires_at' => now()->addDays(30)]);
    $delivery->save();
    $store = app(DatabaseDeliveryStore::class);

    expect($store->claim($delivery->id, 60, 2))->toBeNull()
        ->and($delivery->refresh()->attempts_count)->toBe(0);

    CarbonImmutable::setTestNow('2026-11-23 10:00:01');

    expect($store->claim($delivery->id, 60, 2))->not->toBeNull();
});

it('clears the standing when an endpoint is enabled again', function (): void {
    $endpoint = standingEndpoint(['is_active' => false, 'slow_strikes' => 4, 'paused_until' => '2026-11-23 10:05:00']);

    expect(app(DatabaseDeliveryStore::class)->enableEndpoint($endpoint->id))->toBeTrue()
        ->and(standingOf($endpoint))->toBe([0, null]);
});

it('ends a pause early, keeping the strikes, and leaves a pause that is over', function (): void {
    $paused = standingEndpoint(['slow_strikes' => 4, 'paused_until' => '2026-11-23 10:05:00']);
    $over = standingEndpoint(['slow_strikes' => 2, 'paused_until' => '2026-11-23 09:00:00']);
    app(DatabaseDeliveryStore::class)->endPause($paused->id);
    app(DatabaseDeliveryStore::class)->endPause($over->id);

    expect(standingOf($paused))->toBe([4, '10:00:00'])
        ->and(standingOf($over))->toBe([2, '09:00:00']);
});

it('shares when the slow lane opens again across stores, never moving it backwards', function (): void {
    $first = app(DatabaseDeliveryStore::class);
    app()->forgetInstance(DatabaseDeliveryStore::class);
    $second = app(DatabaseDeliveryStore::class);

    expect($first->slowLaneOpensAt())->toBeNull();

    $first->closeSlowLaneUntil(CarbonImmutable::parse('2026-11-23 10:00:40'));
    $second->closeSlowLaneUntil(CarbonImmutable::parse('2026-11-23 10:00:20'));

    expect($second->slowLaneOpensAt()?->format('H:i:s'))->toBe('10:00:40');

    $second->closeSlowLaneUntil(CarbonImmutable::parse('2026-11-23 10:01:00'));

    expect($first->slowLaneOpensAt()?->format('H:i:s'))->toBe('10:01:00')
        ->and(WebhookDelivery::query()->getConnection()->table('webhook_worker_time')->count())->toBe(1);
});

it('records nothing for an endpoint purged while its attempt was on the wire', function (): void {
    $endpoint = standingEndpoint();
    $delivery = $endpoint->deliveries()->make([
        'event_id' => 'msg_purged', 'event_type' => 'invoice.paid', 'occurred_at' => now(), 'payload_version' => '1', 'max_attempts' => 10,
    ])->usePayload('{}')->forceFill(['next_attempt_at' => now(), 'payload_expires_at' => now()->addDays(30)]);
    $delivery->save();
    $store = app(DatabaseDeliveryStore::class);
    $claim = $store->claim($delivery->id, 60, 2);
    $store->purgeEndpoint($endpoint->id);

    expect($claim)->not->toBeNull()
        ->and($store->recordAttempt($claim, ['attempt' => 1, 'webhook_timestamp' => now()->getTimestamp(), 'signature_schemes' => 'v1', 'attempted_at' => CarbonImmutable::now('UTC'),
            'status' => WebhookAttemptStatusEnum::Failed, 'error_code' => 'timeout', 'duration_ms' => 10_000], ['next_attempt_at' => now()->addMinute()], false, true))->toBeFalse();
});
