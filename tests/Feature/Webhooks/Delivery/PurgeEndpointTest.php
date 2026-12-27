<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Qiick\Outbound\Delivery\WebhookDeliveryCoordinator;
use Qiick\Outbound\Models\WebhookDelivery;
use Qiick\Outbound\Models\WebhookDeliveryAttempt;
use Qiick\Outbound\Models\WebhookEndpoint;
use Qiick\Outbound\Webhooks\SecretRotator;
use Qiick\Outbound\Webhooks\WebhookMessage;

/*
 * An endpoint's secrets and deliveries block its deletion, so the package
 * offers the one order that works.
 */

function purgeableEndpoint(): WebhookEndpoint
{
    $endpoint = WebhookEndpoint::create(['url' => 'https://hooks.example.com/receive']);
    $endpoint->subscriptions()->create(['event_type' => '*']);
    app(SecretRotator::class)->issue($endpoint);

    return $endpoint;
}

it('deletes an endpoint for good with everything that belongs to it', function (bool $isSoftDeleted): void {
    $coordinator = app(WebhookDeliveryCoordinator::class);
    $purged = purgeableEndpoint();
    $kept = purgeableEndpoint();
    $coordinator->dispatch(new WebhookMessage('msg_a', 'invoice.paid', new DateTimeImmutable, ['a' => 1]));

    foreach (WebhookDelivery::query()->get() as $delivery) {
        (new WebhookDeliveryAttempt)->forceFill([
            'delivery_id' => $delivery->id, 'attempt' => 1, 'trigger' => 'schedule', 'status' => 'failed',
            'webhook_timestamp' => 1, 'signature_schemes' => 'v1', 'duration_ms' => 1, 'attempted_at' => now(),
        ])->save();
    }

    if ($isSoftDeleted) {
        $purged->delete();
    }

    expect($coordinator->purgeEndpoint($purged))->toBeTrue()
        ->and(WebhookEndpoint::withTrashed()->pluck('id')->all())->toBe([$kept->id]);

    foreach (['webhook_deliveries', 'webhook_endpoint_secrets', 'webhook_subscriptions'] as $table) {
        expect(DB::table($table)->pluck('endpoint_id')->all())->toBe([$kept->id]);
    }

    expect(WebhookDeliveryAttempt::query()->count())->toBe(1)
        ->and($coordinator->purgeEndpoint($purged))->toBeFalse();
})->with(['active' => false, 'soft-deleted' => true]);

it('purges more deliveries than one block holds', function (): void {
    $endpoint = purgeableEndpoint();
    app(WebhookDeliveryCoordinator::class)->dispatch(new WebhookMessage('msg_a', 'invoice.paid', new DateTimeImmutable, ['a' => 1]));
    $row = (array) DB::table('webhook_deliveries')->first();
    unset($row['id']);
    $copies = array_map(static fn (int $copy): array => [...$row, 'public_id' => (string) Str::uuid(), 'event_id' => "msg_{$copy}"], range(1, 500));

    foreach (array_chunk($copies, 100) as $block) {
        DB::table('webhook_deliveries')->insert($block);
    }

    DB::enableQueryLog();

    expect(app(WebhookDeliveryCoordinator::class)->purgeEndpoint($endpoint))->toBeTrue()
        ->and(WebhookDelivery::query()->count())->toBe(0);

    // No single statement deletes the whole history: two blocks, then the locked last look.
    $deliveryDeletes = array_filter(array_column(DB::getQueryLog(), 'query'), static fn (string $query): bool => preg_match('/^delete from .webhook_deliveries/', $query) === 1);
    expect($deliveryDeletes)->toHaveCount(3);
});
