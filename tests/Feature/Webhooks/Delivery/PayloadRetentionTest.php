<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Qiick\Outbound\Delivery\DatabaseDeliveryStore;
use Qiick\Outbound\Delivery\WebhookDeliveryCoordinator;
use Qiick\Outbound\Enums\WebhookDeliveryStatusEnum;
use Qiick\Outbound\Enums\WebhookExhaustedReasonEnum;
use Qiick\Outbound\Models\WebhookDelivery;
use Qiick\Outbound\Models\WebhookDeliveryAttempt;
use Qiick\Outbound\Models\WebhookEndpoint;
use Qiick\Outbound\Retry\RetryPolicy;
use Qiick\Outbound\Webhooks\SecretRotator;
use Qiick\Outbound\Webhooks\WebhookException;
use Qiick\Outbound\Webhooks\WebhookMessage;

/*
 * Standards review R5 and M12 (the maintainer's decision Q3 of 2026-11-22): the encrypted body
 * is kept for 30 days, which covers the 75 h schedule plus a window for
 * manual redelivery; then only its SHA-256 hash and its length remain.
 */

beforeEach(function (): void {
    CarbonImmutable::setTestNow('2026-11-23 10:00:00');
});

afterEach(function (): void {
    CarbonImmutable::setTestNow();
});

function retentionEndpoint(): WebhookEndpoint
{
    $endpoint = (new WebhookEndpoint)->forceFill(['url' => 'https://hooks.example.com/receive']);
    $endpoint->save();
    $endpoint->subscriptions()->create(['event_type' => 'invoice.paid']);
    app(SecretRotator::class)->issue($endpoint);

    return $endpoint;
}

/**
 * @param  array<string, mixed>  $attributes
 */
function retainedDelivery(string $messageId, array $attributes = [], ?string $subjectPublicId = null): WebhookDelivery
{
    app(WebhookDeliveryCoordinator::class)->dispatch(new WebhookMessage($messageId, 'invoice.paid', new DateTimeImmutable('2026-11-23 09:00:00'), ['n' => 1]), subjectPublicId: $subjectPublicId);
    $delivery = WebhookDelivery::query()->where('event_id', $messageId)->sole();
    $delivery->forceFill($attributes)->save();

    return $delivery->refresh();
}

it('keeps a dispatched body about a person until 30 days after dispatch, or the configured days', function (?int $retentionDays, string $expiresAt): void {
    if ($retentionDays !== null) {
        config()->set('outbound.webhooks.payload_retention_days', $retentionDays);
        $this->app->forgetInstance(DatabaseDeliveryStore::class);
        $this->app->forgetInstance(WebhookDeliveryCoordinator::class);
    }

    retentionEndpoint();

    expect(retainedDelivery('msg_1', subjectPublicId: (string) Str::uuid())->payload_expires_at?->toDateTimeString())->toBe($expiresAt);
})->with([
    'default' => [null, '2026-12-23 10:00:00'],
    // The default plan (10 attempts, Retry-After up to 24 h honoured) can last
    // 9 days and 1 h: longer than 7 days, so the body stays until then.
    'configured, shorter than the retry plan' => [7, '2026-12-02 11:04:30'],
    'configured, longer than the retry plan' => [12, '2026-12-05 10:00:00'],
]);

it('bounds the snapshotted attempt budget and caps subject payload retention at 30 days', function (): void {
    config()->set('outbound.webhooks.max_attempts', 8);
    config()->set('outbound.webhooks.retry_after_cap_seconds', 7 * 86_400);
    $this->app->forgetInstance(DatabaseDeliveryStore::class);
    $endpoint = retentionEndpoint();
    $endpoint->update(['max_attempts' => 100]);

    $delivery = retainedDelivery('msg_bounded', subjectPublicId: (string) Str::uuid());

    expect($delivery->max_attempts)->toBe(8)
        ->and($delivery->payload_expires_at?->toDateTimeString())->toBe('2026-12-23 10:00:00');
});

it('gives a configured zero retry budget its first attempt', function (): void {
    $endpoint = retentionEndpoint();
    $endpoint->update(['max_attempts' => 0]);

    expect(retainedDelivery('msg_first_attempt')->max_attempts)->toBe(1);
});

it('keeps a body about nobody the product named for the retention only, even when the retry plan is longer', function (): void {
    config()->set('outbound.webhooks.payload_retention_days', 7);
    $this->app->forgetInstance(DatabaseDeliveryStore::class);
    $this->app->forgetInstance(WebhookDeliveryCoordinator::class);
    retentionEndpoint();

    // The eraser cannot find it, so it never outlives the retention (the
    // fleet erasure decision: 30 days at most); prune then exhausts it.
    expect(retainedDelivery('msg_1')->payload_expires_at?->toDateTimeString())->toBe('2026-11-30 10:00:00');
});

it('clears expired bodies and keeps their hash and length', function (): void {
    retentionEndpoint();
    $expired = retainedDelivery('msg_expired', ['status' => 'delivered', 'next_attempt_at' => null, 'payload_expires_at' => '2026-11-23 09:59:59']);
    $atTheLimit = retainedDelivery('msg_limit', ['status' => 'exhausted', 'next_attempt_at' => null, 'payload_expires_at' => '2026-11-23 10:00:00']);
    $kept = retainedDelivery('msg_kept', ['status' => 'delivered', 'next_attempt_at' => null, 'payload_expires_at' => '2026-11-23 10:00:01']);
    $hash = $expired->payload_hash;

    $this->artisan('outbound:prune-deliveries')
        ->expectsOutput('Pruned 2 webhook delivery bodies and deleted 0 webhook deliveries.')
        ->assertSuccessful();

    expect($expired->refresh()->payload)->toBeNull()
        ->and($expired->payload_hash)->toBe($hash)
        ->and($expired->payload_bytes)->toBeGreaterThan(0)
        ->and($expired->status)->toBe(WebhookDeliveryStatusEnum::Delivered)
        ->and($atTheLimit->refresh()->payload)->toBeNull()
        ->and($atTheLimit->status)->toBe(WebhookDeliveryStatusEnum::Exhausted)
        ->and($kept->refresh()->payload)->not->toBeNull();

    $this->artisan('outbound:prune-deliveries')->expectsOutput('Pruned 0 webhook delivery bodies and deleted 0 webhook deliveries.')->assertSuccessful();
});

it('stops a pending delivery whose body expired, since nothing is left to sign', function (): void {
    retentionEndpoint();
    $pending = retainedDelivery('msg_pending', ['payload_expires_at' => '2026-11-23 09:00:00', 'next_attempt_at' => '2026-11-23 11:00:00']);

    $this->artisan('outbound:prune-deliveries')->assertSuccessful();
    $pending->refresh();

    expect($pending->payload)->toBeNull()
        ->and($pending->status)->toBe(WebhookDeliveryStatusEnum::Exhausted)
        ->and($pending->exhausted_reason)->toBe(WebhookExhaustedReasonEnum::PayloadExpired)
        ->and($pending->next_attempt_at)->toBeNull();
});

it('leaves a delivery a worker is sending until its lease ends', function (): void {
    retentionEndpoint();
    $inFlight = retainedDelivery('msg_flight', ['payload_expires_at' => '2026-11-23 09:00:00', 'claimed_until' => '2026-11-23 10:01:00']);

    $this->artisan('outbound:prune-deliveries')->expectsOutput('Pruned 0 webhook delivery bodies and deleted 0 webhook deliveries.')->assertSuccessful();

    expect($inFlight->refresh()->payload)->not->toBeNull()
        ->and($inFlight->status)->toBe(WebhookDeliveryStatusEnum::Pending);

    CarbonImmutable::setTestNow('2026-11-23 10:01:00');
    $this->artisan('outbound:prune-deliveries')->expectsOutput('Pruned 1 webhook delivery bodies and deleted 0 webhook deliveries.')->assertSuccessful();

    expect($inFlight->refresh()->payload)->toBeNull();
});

it('refuses a retention of less than a day, or rows kept shorter than bodies, when the application boots', function (array $config, string $message): void {
    $this->configBeforeBoot = $config;

    expect(fn () => $this->refreshApplication())->toThrow(InvalidArgumentException::class, $message);

    $this->configBeforeBoot = [];
    $this->refreshApplication();
})->with([
    'no days' => [['outbound.webhooks.payload_retention_days' => 0], 'outbound.webhooks.payload_retention_days must be at least 1.'],
    'negative' => [['outbound.webhooks.payload_retention_days' => -1], 'outbound.webhooks.payload_retention_days must be at least 1.'],
    'more than 30 days' => [['outbound.webhooks.payload_retention_days' => 31], 'outbound.webhooks.payload_retention_days must be at most 30.'],
    'rows shorter than bodies' => [['outbound.webhooks.payload_retention_days' => 30, 'outbound.webhooks.delivery_retention_days' => 29], 'outbound.webhooks.delivery_retention_days must be at least outbound.webhooks.payload_retention_days.'],
]);

it('boots with a retention of one day and rows kept as long as bodies', function (): void {
    $this->configBeforeBoot = ['outbound.webhooks.payload_retention_days' => 1, 'outbound.webhooks.delivery_retention_days' => 1];
    $this->refreshApplication();

    expect(app(DatabaseDeliveryStore::class))->toBeInstanceOf(DatabaseDeliveryStore::class);

    $this->configBeforeBoot = [];
    $this->refreshApplication();
});

it('rejects invalid delivery ceilings at boot', function (string $key, int $value, int $maximum): void {
    $this->configBeforeBoot = [$key => $value];

    expect(fn () => $this->refreshApplication())
        ->toThrow(InvalidArgumentException::class, "{$key} must be between 1 and {$maximum}.");
})->with([
    'no attempts' => ['outbound.webhooks.max_attempts', 0, 255],
    'attempt count above column range' => ['outbound.webhooks.max_attempts', 256, 255],
    'no concurrent sends' => ['outbound.webhooks.max_concurrency', 0, 65_535],
    'concurrency above column range' => ['outbound.webhooks.max_concurrency', 65_536, 65_535],
]);

it('accepts the boundaries of the delivery ceiling ranges at boot', function (int $attempts, int $concurrency): void {
    $this->configBeforeBoot = [
        'outbound.webhooks.max_attempts' => $attempts,
        'outbound.webhooks.max_concurrency' => $concurrency,
    ];
    $this->refreshApplication();

    expect($this->app->make(DatabaseDeliveryStore::class))->toBeInstanceOf(DatabaseDeliveryStore::class);
})->with([
    'minimum' => [1, 1],
    'column capacity' => [255, 65_535],
]);

it('drops a pending redelivery request when the body expires', function (): void {
    retentionEndpoint();
    $operatorId = (int) DB::table('users')->insertGetId(['name' => 'Operator', 'email' => 'op@example.com', 'password' => 'x']);
    $pending = retainedDelivery('msg_asked', [
        'payload_expires_at' => '2026-11-23 09:00:00',
        'next_attempt_trigger' => 'manual',
        'next_attempt_triggered_by' => $operatorId,
    ]);

    $this->artisan('outbound:prune-deliveries')->assertSuccessful();
    $pending->refresh();

    expect($pending->status)->toBe(WebhookDeliveryStatusEnum::Exhausted)
        ->and($pending->next_attempt_trigger)->toBeNull()
        ->and($pending->next_attempt_triggered_by)->toBeNull();
});

/*
 * Adversarial review of #37.
 */

it('keeps the body until the end of the retry plan when Retry-After is not honoured, or the retention when longer', function (): void {
    config()->set('outbound.webhooks.respect_retry_after', false);
    config()->set('outbound.webhooks.payload_retention_days', 2);

    foreach ([RetryPolicy::class, DatabaseDeliveryStore::class, WebhookDeliveryCoordinator::class] as $singleton) {
        $this->app->forgetInstance($singleton);
    }
    retentionEndpoint();

    // 9 retries on the standard delays plus their jitter, plus an hour of slack.
    expect(retainedDelivery('msg_1', subjectPublicId: (string) Str::uuid())->payload_expires_at?->toDateTimeString())->toBe('2026-11-26 14:39:07');
});

it('deletes settled deliveries and their attempts once the row retention ends', function (): void {
    config()->set('outbound.webhooks.delivery_retention_days', 90);
    $this->app->forgetInstance(DatabaseDeliveryStore::class);
    retentionEndpoint();
    $prunedBody = ['payload' => null, 'payload_expires_at' => '2026-09-24 10:00:00'];
    $old = retainedDelivery('msg_old', ['status' => 'delivered', 'next_attempt_at' => null, ...$prunedBody, 'created_at' => '2026-08-25 09:59:59']);
    $old->attempts()->make()->forceFill(['attempt' => 1, 'status' => 'delivered', 'webhook_timestamp' => 1, 'signature_schemes' => 'v1', 'attempted_at' => '2026-08-25 10:00:00'])->save();
    $atTheLimit = retainedDelivery('msg_limit', ['status' => 'exhausted', 'next_attempt_at' => null, ...$prunedBody, 'created_at' => '2026-08-25 10:00:00']);
    $recent = retainedDelivery('msg_recent', ['status' => 'delivered', 'next_attempt_at' => null, ...$prunedBody, 'created_at' => '2026-08-25 10:00:01']);
    $oldPending = retainedDelivery('msg_pending', ['created_at' => '2026-08-01 10:00:00', 'payload_expires_at' => '2026-12-31 00:00:00']);

    $this->artisan('outbound:prune-deliveries')
        ->expectsOutput('Pruned 0 webhook delivery bodies and deleted 2 webhook deliveries.')
        ->assertSuccessful();

    expect(WebhookDelivery::query()->whereKey($old->id)->exists())->toBeFalse()
        ->and(WebhookDeliveryAttempt::query()->count())->toBe(0)
        ->and(WebhookDelivery::query()->whereKey($atTheLimit->id)->exists())->toBeFalse()
        ->and(WebhookDelivery::query()->whereKey($recent->id)->exists())->toBeTrue()
        ->and(WebhookDelivery::query()->whereKey($oldPending->id)->exists())->toBeTrue();
});

it('prunes in blocks, so a large backlog never takes one long transaction', function (): void {
    $endpoint = retentionEndpoint();
    $rows = [];

    foreach (range(1, 1001) as $number) {
        $rows[] = [
            'public_id' => (string) Str::uuid7(),
            'endpoint_id' => $endpoint->id,
            'event_id' => "msg_{$number}",
            'event_type' => 'invoice.paid',
            'occurred_at' => '2026-11-01 10:00:00',
            'payload_version' => '1',
            'status' => 'delivered',
            'max_attempts' => 10,
            'payload' => encrypt('{}', false),
            'payload_hash' => hash('sha256', '{}'),
            'payload_bytes' => 2,
            'payload_expires_at' => '2026-11-22 10:00:00',
            'created_at' => '2026-11-01 10:00:00',
            'updated_at' => '2026-11-01 10:00:00',
        ];
    }

    foreach (array_chunk($rows, 200) as $chunk) {
        DB::table('webhook_deliveries')->insert($chunk);
    }
    $bodyUpdates = 0;
    $rowDeletes = 0;
    DB::listen(function ($query) use (&$bodyUpdates, &$rowDeletes): void {
        // SQLite and PostgreSQL quote identifiers with ", MySQL and MariaDB with `.
        if (preg_match('/^update .*[`"]payload[`"] = \?/', $query->sql) === 1) {
            $bodyUpdates++;
        }

        if (preg_match('/^delete from [`"]webhook_deliveries[`"]/', $query->sql) === 1) {
            $rowDeletes++;
        }
    });

    $this->artisan('outbound:prune-deliveries')->expectsOutput('Pruned 1001 webhook delivery bodies and deleted 0 webhook deliveries.')->assertSuccessful();

    expect(WebhookDelivery::query()->whereNotNull('payload')->count())->toBe(0)
        ->and($bodyUpdates)->toBe(3);

    $rowDeletes = 0;
    CarbonImmutable::setTestNow('2027-01-30 10:00:00');
    $this->artisan('outbound:prune-deliveries')->expectsOutput('Pruned 0 webhook delivery bodies and deleted 1001 webhook deliveries.')->assertSuccessful();

    expect(WebhookDelivery::query()->count())->toBe(0)
        ->and($rowDeletes)->toBe(3);
});

it('refuses to redeliver a body that has expired but is not pruned yet', function (): void {
    $endpoint = retentionEndpoint();
    $expired = retainedDelivery('msg_expired', ['status' => 'exhausted', 'next_attempt_at' => null, 'payload_expires_at' => '2026-11-23 10:00:00', 'created_at' => '2026-11-22 12:00:00']);

    expect(fn () => app(WebhookDeliveryCoordinator::class)->redeliver($expired))->toThrow(WebhookException::class, 'Webhook delivery body has been pruned or has expired; it cannot be redelivered.')
        ->and(app(WebhookDeliveryCoordinator::class)->redeliverRange($endpoint, CarbonImmutable::parse('2026-11-22', 'UTC'), CarbonImmutable::parse('2026-11-23', 'UTC'), [WebhookDeliveryStatusEnum::Exhausted]))->toBe(0)
        ->and($expired->refresh()->status)->toBe(WebhookDeliveryStatusEnum::Exhausted);
});

/*
 * Re-review of #37, B1: the body can outlive payload_retention_days (the
 * retry plan is longer), so a row kept just as long must wait for the body.
 */

it('keeps a settled delivery while its body may still be redelivered, even past the row retention', function (): void {
    config()->set('outbound.webhooks.payload_retention_days', 7);
    config()->set('outbound.webhooks.delivery_retention_days', 7);
    $this->app->forgetInstance(DatabaseDeliveryStore::class);
    $this->app->forgetInstance(WebhookDeliveryCoordinator::class);
    retentionEndpoint();
    $delivered = retainedDelivery('msg_live_body', ['status' => 'delivered', 'next_attempt_at' => null], (string) Str::uuid());

    expect($delivered->payload_expires_at?->toDateTimeString())->toBe('2026-12-02 11:04:30');

    CarbonImmutable::setTestNow('2026-12-02 11:04:29');
    $this->artisan('outbound:prune-deliveries')->expectsOutput('Pruned 0 webhook delivery bodies and deleted 0 webhook deliveries.')->assertSuccessful();

    expect($delivered->refresh()->payload)->not->toBeNull();

    CarbonImmutable::setTestNow('2026-12-02 11:04:30');
    $this->artisan('outbound:prune-deliveries')->expectsOutput('Pruned 1 webhook delivery bodies and deleted 1 webhook deliveries.')->assertSuccessful();

    expect(WebhookDelivery::query()->whereKey($delivered->id)->exists())->toBeFalse();
});

it('reports what it would prune with --dry-run and changes nothing', function (): void {
    config()->set('outbound.webhooks.payload_retention_days', 7);
    config()->set('outbound.webhooks.delivery_retention_days', 7);
    $this->app->forgetInstance(DatabaseDeliveryStore::class);
    $this->app->forgetInstance(WebhookDeliveryCoordinator::class);
    retentionEndpoint();
    $delivered = retainedDelivery('msg_dry_run', ['status' => 'delivered', 'next_attempt_at' => null], (string) Str::uuid());
    $pending = retainedDelivery('msg_dry_pending', ['payload_expires_at' => '2026-11-23 09:00:00', 'next_attempt_at' => '2026-11-23 11:00:00']);
    $leased = retainedDelivery('msg_dry_leased', [
        'payload_expires_at' => '2026-11-23 09:00:00',
        'claimed_until' => '2026-12-03 10:00:00',
    ]);
    CarbonImmutable::setTestNow('2026-12-02 11:04:30');
    $store = app(DatabaseDeliveryStore::class);
    $beforeExpiry = CarbonImmutable::parse('2026-11-23 08:00:00', 'UTC');

    expect($store->countExpired($beforeExpiry))->toBe(['payloads' => 0, 'deliveries' => 0])
        ->and($store->pruneExpiredPayloads($beforeExpiry))->toBe(0)
        ->and($store->deleteExpiredDeliveries($beforeExpiry))->toBe(0);

    $this->artisan('outbound:prune-deliveries', ['--dry-run' => true])
        ->expectsOutput('Would prune 2 webhook delivery bodies and delete 2 webhook deliveries (dry run, nothing changed).')
        ->assertSuccessful();

    expect($delivered->refresh()->payload)->not->toBeNull()
        ->and($pending->refresh()->payload)->not->toBeNull()
        ->and($pending->status)->toBe(WebhookDeliveryStatusEnum::Pending);

    // The pending one is exhausted by the prune, then old enough to delete.
    $this->artisan('outbound:prune-deliveries')
        ->expectsOutput('Pruned 2 webhook delivery bodies and deleted 2 webhook deliveries.')
        ->assertSuccessful();

    expect($leased->refresh()->payload)->not->toBeNull();
});
