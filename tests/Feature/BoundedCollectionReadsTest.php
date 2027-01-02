<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Qiick\Outbound\Data\CollectionPageSizeData;
use Qiick\Outbound\Delivery\DatabaseDeliveryStore;
use Qiick\Outbound\Delivery\WebhookDeliveryCoordinator;
use Qiick\Outbound\Enums\WebhookDeliveryStatusEnum;
use Qiick\Outbound\Erasure\OutboundEraser;
use Qiick\Outbound\Export\OutboundExporter;
use Qiick\Outbound\Models\WebhookDelivery;
use Qiick\Outbound\Models\WebhookEndpoint;
use Qiick\Outbound\Webhooks\WebhookMessage;

/*
 * Bounded collection reads: dispatch, erasure and export must return the same
 * rows as a full load, including the decisive row past the first page.
 * Dispatch and export page every collection read. Erasure locks each matching
 * id set once, then pages the writes and the attempt walks over that list.
 */

beforeEach(function (): void {
    CarbonImmutable::setTestNow('2026-11-26 10:00:00');
    $this->app->instance(CollectionPageSizeData::class, new CollectionPageSizeData(1));
    $this->app->forgetInstance(DatabaseDeliveryStore::class);
    $this->app->forgetInstance(WebhookDeliveryCoordinator::class);
});

afterEach(function (): void {
    CarbonImmutable::setTestNow();
});

/**
 * @param  list<string>  $selectStatements
 */
function expectPagedTableReads(array $selectStatements, string $tableName): void
{
    $collectionReads = [];

    foreach ($selectStatements as $selectStatement) {
        $unquotedStatement = strtolower(str_replace(['"', '`'], '', $selectStatement));

        if (! str_contains($unquotedStatement, $tableName)) {
            continue;
        }

        if (preg_match('/\b(?:max|count)\s*\(/i', $unquotedStatement) === 1) {
            continue;
        }

        $collectionReads[] = $unquotedStatement;
        expect($unquotedStatement)->toContain('limit');
    }

    expect($collectionReads)->not->toBeEmpty();
}

function boundedEndpoint(array $attributes = []): WebhookEndpoint
{
    $endpoint = (new WebhookEndpoint)->forceFill(['url' => 'https://hooks.example.com/receive', ...$attributes]);
    $endpoint->save();
    $endpoint->subscriptions()->create(['event_type' => 'invoice.paid']);

    return $endpoint;
}

it('fans an event out across endpoint pages and still delivers to the last subscriber', function (): void {
    $firstEndpoint = boundedEndpoint();
    $secondEndpoint = boundedEndpoint();
    $decisiveEndpoint = boundedEndpoint();
    $selectStatements = [];
    DB::listen(function (object $query) use (&$selectStatements): void {
        if (preg_match('/^\s*select/i', $query->sql) === 1) {
            $selectStatements[] = $query->sql;
        }
    });

    $createdDeliveries = app(WebhookDeliveryCoordinator::class)->dispatch(
        new WebhookMessage('msg_paged_fanout', 'invoice.paid', new DateTimeImmutable('2026-11-26 09:00:00'), ['invoice' => 'inv_1']),
    );

    expect($createdDeliveries)->toHaveCount(3)
        ->and($createdDeliveries->pluck('endpoint_id')->all())->toBe([$firstEndpoint->id, $secondEndpoint->id, $decisiveEndpoint->id])
        ->and(WebhookDelivery::query()->where('endpoint_id', $decisiveEndpoint->id)->exists())->toBeTrue();

    expectPagedTableReads($selectStatements, 'webhook_endpoints');
});

it('erases every matching row across pages, including the last delivery, endpoint and attempt', function (): void {
    $userId = (int) DB::table('users')->insertGetId(['name' => 'Person', 'email' => 'paged-'.Str::random(8).'@example.com', 'password' => 'x']);
    $userPublicId = (string) Str::uuid();
    $firstEndpoint = boundedEndpoint(['created_by' => $userId]);
    boundedEndpoint(['created_by' => $userId]);
    $decisiveEndpoint = boundedEndpoint(['created_by' => $userId]);

    app(WebhookDeliveryCoordinator::class)->dispatch(
        new WebhookMessage('msg_paged_erase', 'invoice.paid', new DateTimeImmutable('2026-11-26 09:00:00'), ['email' => 'person@example.com']),
        subjectPublicId: $userPublicId,
    );

    $deliveries = WebhookDelivery::query()->orderBy('id')->get();
    expect($deliveries)->toHaveCount(3);

    foreach ($deliveries as $delivery) {
        $delivery->attempts()->make()->forceFill([
            'attempt' => 1,
            'triggered_by' => $userId,
            'status' => 'failed',
            'webhook_timestamp' => 1,
            'signature_schemes' => 'v1',
            'attempted_at' => CarbonImmutable::now(),
        ])->save();
    }

    $decisiveDelivery = $deliveries->last();
    $selectStatements = [];
    DB::listen(function (object $query) use (&$selectStatements): void {
        if (preg_match('/^\s*select/i', $query->sql) === 1) {
            $selectStatements[] = $query->sql;
        }
    });

    $report = app(OutboundEraser::class)->erase((string) $userId, $userPublicId, OutboundEraser::ANONYMISE);

    expect($report->stores['webhook_endpoints']['anonymised'])->toBe(3)
        ->and($report->stores['webhook_deliveries']['anonymised'])->toBe(3)
        ->and($report->stores['webhook_delivery_attempts']['anonymised'])->toBe(3)
        ->and($decisiveEndpoint->refresh()->created_by)->toBeNull()
        ->and($decisiveDelivery->refresh()->status)->toBe(WebhookDeliveryStatusEnum::Cancelled)
        ->and($decisiveDelivery->payload)->toBeNull()
        ->and($decisiveDelivery->subject_public_id)->toBeNull()
        ->and(DB::table('webhook_delivery_attempts')->where('triggered_by', $userId)->count())->toBe(0)
        ->and($firstEndpoint->refresh()->created_by)->toBeNull();

    expect($selectStatements)->not->toBeEmpty();
    expectPagedTableReads($selectStatements, 'webhook_delivery_attempts');
});

it('exports every owned endpoint, secret, delivery and attempt across pages', function (): void {
    $userId = (int) DB::table('users')->insertGetId(['name' => 'Person', 'email' => 'export-paged-'.Str::random(8).'@example.com', 'password' => 'x']);
    $userPublicId = (string) Str::uuid();
    $firstEndpoint = boundedEndpoint(['created_by' => $userId, 'headers' => ['X-Test' => 'one']]);
    boundedEndpoint(['created_by' => $userId, 'headers' => ['X-Test' => 'two']]);
    $decisiveEndpoint = boundedEndpoint(['created_by' => $userId, 'headers' => ['X-Test' => 'three']]);
    $firstSecretPublicId = (string) Str::uuid();
    $decisiveSecretPublicId = (string) Str::uuid();
    DB::table('webhook_endpoint_secrets')->insert([
        [
            'public_id' => $firstSecretPublicId,
            'endpoint_id' => $firstEndpoint->id,
            'scheme' => 'v1',
            'secret' => encrypt('whsec_one', false),
            'is_primary' => true,
            'created_at' => CarbonImmutable::now(),
            'updated_at' => CarbonImmutable::now(),
        ],
        [
            'public_id' => $decisiveSecretPublicId,
            'endpoint_id' => $decisiveEndpoint->id,
            'scheme' => 'v1',
            'secret' => encrypt('whsec_three', false),
            'is_primary' => true,
            'created_at' => CarbonImmutable::now(),
            'updated_at' => CarbonImmutable::now(),
        ],
    ]);

    app(WebhookDeliveryCoordinator::class)->dispatch(
        new WebhookMessage('msg_paged_export', 'invoice.paid', new DateTimeImmutable('2026-11-26 09:00:00'), ['email' => 'person@example.com']),
        subjectPublicId: $userPublicId,
    );
    $deliveries = WebhookDelivery::query()->orderBy('id')->get();
    expect($deliveries)->toHaveCount(3);

    foreach ($deliveries->take(2) as $delivery) {
        $delivery->attempts()->make()->forceFill([
            'attempt' => 1,
            'triggered_by' => $userId,
            'status' => 'failed',
            'webhook_timestamp' => 1,
            'signature_schemes' => 'v1',
            'attempted_at' => CarbonImmutable::now(),
        ])->save();
    }

    $decisiveDelivery = $deliveries->last();
    $decisiveAttempt = $decisiveDelivery->attempts()->make()->forceFill([
        'attempt' => 2,
        'triggered_by' => $userId,
        'status' => 'failed',
        'webhook_timestamp' => 1,
        'signature_schemes' => 'v1',
        'attempted_at' => CarbonImmutable::now(),
    ]);
    $decisiveAttempt->save();

    $selectStatements = [];
    DB::listen(function (object $query) use (&$selectStatements): void {
        if (preg_match('/^\s*select/i', $query->sql) === 1) {
            $selectStatements[] = $query->sql;
        }
    });

    $export = app(OutboundExporter::class)->export((string) $userId, $userPublicId);
    $endpointPublicIds = array_column(array_filter(
        $export['webhook_endpoints']['rows'],
        static fn (array $row): bool => ($row['type'] ?? null) === 'webhook_endpoint',
    ), 'public_id');
    $secretPublicIds = array_column(array_filter(
        $export['webhook_endpoints']['rows'],
        static fn (array $row): bool => ($row['type'] ?? null) === 'webhook_endpoint_secret',
    ), 'public_id');

    expect($endpointPublicIds)->toContain($decisiveEndpoint->public_id)
        ->and($secretPublicIds)->toContain($decisiveSecretPublicId)
        ->and(array_column($export['webhook_deliveries']['rows'], 'public_id'))->toContain($decisiveDelivery->public_id)
        ->and(array_column($export['webhook_delivery_attempts']['rows'], 'public_id'))->toContain($decisiveAttempt->public_id)
        ->and($export['webhook_deliveries']['rows'])->toHaveCount(3)
        ->and($export['webhook_delivery_attempts']['rows'])->toHaveCount(3);

    expectPagedTableReads($selectStatements, 'webhook_endpoints');
    expectPagedTableReads($selectStatements, 'webhook_endpoint_secrets');
    expectPagedTableReads($selectStatements, 'webhook_deliveries');
    expectPagedTableReads($selectStatements, 'webhook_delivery_attempts');
});

it('does not erase a delivery committed after the locked id list is read', function (): void {
    $userPublicId = (string) Str::uuid();
    $endpoint = boundedEndpoint();
    app(WebhookDeliveryCoordinator::class)->dispatch(
        new WebhookMessage('msg_locked_first', 'invoice.paid', new DateTimeImmutable('2026-11-26 09:00:00'), ['email' => 'person@example.com']),
        subjectPublicId: $userPublicId,
    );
    $firstDelivery = WebhookDelivery::query()->sole();
    $insertedDuringRun = false;

    DB::listen(function (object $query) use ($firstDelivery, $endpoint, $userPublicId, &$insertedDuringRun): void {
        if ($insertedDuringRun || preg_match('/^\s*select/i', $query->sql) !== 1) {
            return;
        }

        $unquotedSql = strtolower(str_replace(['"', '`'], '', $query->sql));

        if (! str_contains($unquotedSql, 'webhook_deliveries') || str_contains($unquotedSql, 'webhook_delivery_attempts')) {
            return;
        }

        $insertedDuringRun = true;
        $copy = $firstDelivery->getRawOriginal();
        unset($copy['id']);
        $copy['public_id'] = (string) Str::uuid();
        $copy['event_id'] = 'msg_locked_during_run';
        $copy['endpoint_id'] = $endpoint->id;
        $copy['subject_public_id'] = strtolower($userPublicId);
        DB::table('webhook_deliveries')->insert($copy);
    });

    $report = app(OutboundEraser::class)->erase('100001', $userPublicId, OutboundEraser::ANONYMISE);
    $lateDelivery = DB::table('webhook_deliveries')->where('event_id', 'msg_locked_during_run')->first();

    expect($insertedDuringRun)->toBeTrue()
        ->and($report->stores['webhook_deliveries']['anonymised'])->toBe(1)
        ->and($firstDelivery->refresh()->subject_public_id)->toBeNull()
        ->and($lateDelivery)->not->toBeNull()
        ->and($lateDelivery->subject_public_id)->toBe(strtolower($userPublicId))
        ->and($lateDelivery->payload)->not->toBeNull();
});
