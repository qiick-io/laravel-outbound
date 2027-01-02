<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Qiick\Outbound\Data\CollectionPageSizeData;
use Qiick\Outbound\Delivery\WebhookDeliveryConcurrencyException;
use Qiick\Outbound\Delivery\WebhookDeliveryCoordinator;
use Qiick\Outbound\Enums\WebhookDeliveryStatusEnum;
use Qiick\Outbound\Erasure\ErasureReport;
use Qiick\Outbound\Erasure\OutboundEraser;
use Qiick\Outbound\Events\SubjectErasedEvent;
use Qiick\Outbound\Export\OutboundExporter;
use Qiick\Outbound\Models\WebhookDelivery;
use Qiick\Outbound\Models\WebhookEndpoint;
use Qiick\Outbound\Webhooks\WebhookMessage;

/*
 * The package's own erasure rules, beside the fleet suite in tests/Erasure:
 * outbound always anonymises (endpoints and the delivery log belong to the
 * organisation), cancels the pending deliveries the product queued about the
 * person, and drops the payload of every delivery about them.
 */

beforeEach(function (): void {
    CarbonImmutable::setTestNow('2026-11-26 10:00:00');
});

afterEach(function (): void {
    CarbonImmutable::setTestNow();
});

function erasureUserId(): int
{
    return (int) DB::table('users')->insertGetId(['name' => 'Person', 'email' => 'person-'.Str::random(8).'@example.com', 'password' => 'x']);
}

function erasureEndpoint(?int $createdBy = null): WebhookEndpoint
{
    $endpoint = (new WebhookEndpoint)->forceFill(['url' => 'https://hooks.example.com/receive', 'created_by' => $createdBy]);
    $endpoint->save();
    $endpoint->subscriptions()->create(['event_type' => 'person.updated']);

    return $endpoint;
}

function erasureDelivery(string $messageId, ?string $subjectPublicId, array $changes = []): WebhookDelivery
{
    app(WebhookDeliveryCoordinator::class)->dispatch(
        new WebhookMessage($messageId, 'person.updated', new DateTimeImmutable('2026-11-26 09:00:00'), ['email' => 'person@example.com']),
        subjectPublicId: $subjectPublicId,
    );
    $delivery = WebhookDelivery::query()->where('event_id', $messageId)->sole();
    $delivery->forceFill($changes)->save();

    return $delivery->refresh();
}

/**
 * @param  list<string>  $publicIds
 */
function eraseSubject(string $userId, string $userPublicId, array $publicIds = [], bool $isDryRun = false, string $mode = OutboundEraser::ANONYMISE): ErasureReport
{
    return app(OutboundEraser::class)->erase($userId, $userPublicId, $mode, $publicIds, ['person@example.com'], dryRun: $isDryRun);
}

it('keeps subject operations within the database bind budget', function (string $operation): void {
    $subjectPublicId = (string) Str::uuid();
    erasureEndpoint();
    $template = erasureDelivery('msg_template', $subjectPublicId)->getRawOriginal();
    unset($template['id']);
    $encryptedCopy = static function (int $number) use ($template): array {
        $publicId = (string) Str::uuid();

        return [
            ...$template, 'public_id' => $publicId, 'event_id' => "msg_{$number}",
            'payload' => (new WebhookDelivery)->forceFill(['public_id' => $publicId, 'endpoint_id' => $template['endpoint_id']])->usePayload('{}')->getAttributes()['payload'],
            'payload_hash' => 'sha256:'.hash('sha256', '{}'),
        ];
    };
    $bindLimit = 1_000;
    $deliveryCount = $bindLimit + 1;

    foreach (array_chunk(range(1, $deliveryCount - 1), 25) as $numbers) {
        DB::table('webhook_deliveries')->insert(array_map($encryptedCopy, $numbers));
    }

    $attempt = [
        'attempt' => 1,
        'status' => 'failed',
        'webhook_timestamp' => 1,
        'signature_schemes' => 'v1',
        'attempted_at' => CarbonImmutable::now(),
        'created_at' => CarbonImmutable::now(),
        'metadata' => '{"customer":"test-subject"}',
    ];

    foreach (DB::table('webhook_deliveries')->select('id')->lazyById(25)->chunk(25) as $deliveries) {
        DB::table('webhook_delivery_attempts')->insert($deliveries->map(static fn (object $delivery): array => [
            ...$attempt, 'public_id' => (string) Str::uuid(), 'delivery_id' => $delivery->id,
        ])->all());
    }

    $isBudgetEnforced = true;
    DB::connection()->beforeExecuting(static function (string $statement, array $bindings) use ($bindLimit, &$isBudgetEnforced): void {
        if ($isBudgetEnforced && count($bindings) > $bindLimit) {
            throw new PDOException('Test database bind budget exceeded.');
        }
    });

    try {
        if ($operation === 'export') {
            $export = app(OutboundExporter::class)->export('100001', $subjectPublicId);
            expect($export['webhook_deliveries']['rows'])->toHaveCount($deliveryCount)
                ->and($export['webhook_delivery_attempts']['rows'])->toHaveCount($deliveryCount);
        } else {
            $report = eraseSubject('100001', $subjectPublicId);
            expect($report->stores['webhook_deliveries']['anonymised'])->toBe($deliveryCount)
                ->and($report->stores['webhook_delivery_attempts']['anonymised'])->toBe($deliveryCount)
                ->and(WebhookDelivery::query()->whereNotNull('subject_public_id')->count())->toBe(0)
                ->and(DB::table('webhook_delivery_attempts')->whereNotNull('metadata')->count())->toBe(0);
        }
    } finally {
        $isBudgetEnforced = false;
    }
})->with(['export', 'erase']);

it('stamps erasure writes in UTC when the app timezone is Asia/Tokyo', function (): void {
    $previousTimezone = date_default_timezone_get();
    config()->set('app.timezone', 'Asia/Tokyo');
    date_default_timezone_set('Asia/Tokyo');

    try {
        CarbonImmutable::setTestNow('2026-11-26T09:00:00+09:00');
        $userId = erasureUserId();
        $userPublicId = (string) Str::uuid();
        $endpoint = erasureEndpoint($userId);
        $subject = erasureDelivery('msg_subject_utc', $userPublicId);
        $requested = erasureDelivery('msg_requested_utc', null, ['next_attempt_triggered_by' => $userId]);
        $claimed = erasureDelivery('msg_claimed_utc', null, ['claimed_triggered_by' => $userId]);
        CarbonImmutable::setTestNow('2026-11-26T10:00:00+09:00');

        eraseSubject((string) $userId, $userPublicId);

        expect($endpoint->refresh()->getRawOriginal('updated_at'))->toBe('2026-11-26 01:00:00')
            ->and($subject->refresh()->getRawOriginal('updated_at'))->toBe('2026-11-26 01:00:00')
            ->and($requested->refresh()->getRawOriginal('updated_at'))->toBe('2026-11-26 01:00:00')
            ->and($claimed->refresh()->getRawOriginal('updated_at'))->toBe('2026-11-26 01:00:00');
    } finally {
        date_default_timezone_set($previousTimezone);
    }
});

it('cancels the pending deliveries about the person and drops the payload of every delivery about them', function (): void {
    $userPublicId = (string) Str::uuid();
    $apiKeyPublicId = (string) Str::uuid();
    erasureEndpoint();
    $pending = erasureDelivery('msg_pending', $userPublicId);
    $delivered = erasureDelivery('msg_delivered', $apiKeyPublicId, ['status' => WebhookDeliveryStatusEnum::Delivered, 'next_attempt_at' => null]);
    $someoneElse = erasureDelivery('msg_other', (string) Str::uuid());
    $unattributed = erasureDelivery('msg_unattributed', null);
    CarbonImmutable::setTestNow('2026-11-26 11:00:00');

    $report = eraseSubject('100001', $userPublicId, [$apiKeyPublicId]);

    expect($pending->refresh())
        ->status->toBe(WebhookDeliveryStatusEnum::Cancelled)
        ->payload->toBeNull()
        ->subject_public_id->toBeNull()
        ->next_attempt_at->toBeNull()
        ->and($delivered->refresh())
        ->status->toBe(WebhookDeliveryStatusEnum::Delivered)
        ->payload->toBeNull()
        ->payload_hash->toBeNull()
        ->subject_public_id->toBeNull()
        ->updated_at->toEqual(CarbonImmutable::now())
        ->and($someoneElse->refresh())
        ->status->toBe(WebhookDeliveryStatusEnum::Pending)
        ->payload->not->toBeNull()
        ->payload_hash->not->toBeNull()
        ->subject_public_id->not->toBeNull()
        ->and($unattributed->refresh()->payload)->not->toBeNull()
        ->and($report->stores['webhook_deliveries'])->toBe(['deleted' => 0, 'anonymised' => 2, 'kept' => 0, 'reason' => null]);
});

it('unlinks the person from the endpoints they created and the attempts and redeliveries they asked for', function (): void {
    $userId = erasureUserId();
    $otherUserId = erasureUserId();
    $endpoint = erasureEndpoint($userId);
    $trashedEndpoint = erasureEndpoint($userId);
    $trashedEndpoint->delete();
    $delivery = erasureDelivery('msg_1', null, ['next_attempt_triggered_by' => $userId]);
    $otherDelivery = erasureDelivery('msg_2', null, ['next_attempt_triggered_by' => $otherUserId]);
    $otherEndpoint = erasureEndpoint($otherUserId);

    foreach ([$userId, $userId, $otherUserId] as $attempt => $triggeredBy) {
        $delivery->attempts()->make()->forceFill([
            'attempt' => $attempt + 1, 'triggered_by' => $triggeredBy, 'status' => 'failed', 'webhook_timestamp' => 1,
            'signature_schemes' => 'v1', 'attempted_at' => CarbonImmutable::now(),
        ])->save();
    }

    CarbonImmutable::setTestNow('2026-11-26 11:00:00');

    $report = eraseSubject((string) $userId, (string) Str::uuid(), mode: OutboundEraser::DELETE);

    expect(DB::table('webhook_endpoints')->whereIn('id', [$endpoint->id, $trashedEndpoint->id])->pluck('created_by')->all())->toBe([null, null])
        ->and($endpoint->refresh()->updated_at)->toEqual(CarbonImmutable::now())
        ->and($otherEndpoint->refresh()->created_by)->toBe($otherUserId)
        ->and($delivery->refresh()->next_attempt_triggered_by)->toBeNull()
        ->and($delivery->updated_at)->toEqual(CarbonImmutable::now())
        ->and($delivery->payload)->not->toBeNull()
        ->and($otherDelivery->refresh()->next_attempt_triggered_by)->toBe($otherUserId)
        ->and(DB::table('webhook_delivery_attempts')->orderBy('attempt')->pluck('triggered_by')->all())->toBe([null, null, $otherUserId])
        ->and($report->toArray())->toBe([
            'package' => 'qiick/laravel-outbound',
            'mode' => OutboundEraser::DELETE,
            'dry_run' => false,
            'stores' => [
                'webhook_endpoints' => ['deleted' => 0, 'anonymised' => 2, 'kept' => 0, 'reason' => null],
                'webhook_deliveries' => ['deleted' => 0, 'anonymised' => 1, 'kept' => 0, 'reason' => null],
                'webhook_delivery_attempts' => ['deleted' => 0, 'anonymised' => 2, 'kept' => 0, 'reason' => null],
            ],
        ])
        ->and($report->changed())->toBe(5);
});

it('counts a delivery about the person once when they also asked for its redelivery', function (): void {
    $userId = erasureUserId();
    $userPublicId = (string) Str::uuid();
    erasureEndpoint();
    erasureDelivery('msg_1', $userPublicId, ['next_attempt_triggered_by' => $userId]);

    $report = eraseSubject((string) $userId, $userPublicId);

    expect($report->stores['webhook_deliveries']['anonymised'])->toBe(1)
        ->and(WebhookDelivery::query()->sole()->next_attempt_triggered_by)->toBeNull();
});

it('changes nothing on a second run, and nothing for a person with no data', function (): void {
    $userId = erasureUserId();
    $userPublicId = (string) Str::uuid();
    erasureEndpoint($userId);
    erasureDelivery('msg_1', $userPublicId, ['next_attempt_triggered_by' => $userId]);

    $firstReport = eraseSubject((string) $userId, $userPublicId);
    $secondReport = eraseSubject((string) $userId, $userPublicId);

    expect($firstReport->changed())->toBe(2)
        ->and($secondReport->changed())->toBe(0)
        ->and(eraseSubject('100009', (string) Str::uuid())->changed())->toBe(0);
});

it('matches the user columns only for a decimal user key, so a textual key never coerces to another user', function (): void {
    $userId = erasureUserId();
    $userPublicId = (string) Str::uuid();
    $endpoint = erasureEndpoint($userId);
    $delivery = erasureDelivery('msg_1', $userPublicId);
    $unattributed = erasureDelivery('msg_2', null);
    erasureEndpoint();
    $unattributed->attempts()->make()->forceFill([
        'attempt' => 1, 'status' => 'failed', 'webhook_timestamp' => 1, 'signature_schemes' => 'v1', 'attempted_at' => CarbonImmutable::now(),
    ])->save();

    foreach (['0'.$userId, $userId.'abc', '0198c0b6-3c3e-7d3f-9a3e-2f1f3b9b6a11'] as $textualKey) {
        eraseSubject($textualKey, (string) Str::uuid());
    }

    $report = eraseSubject('user-'.$userId, $userPublicId);

    expect($endpoint->refresh()->created_by)->toBe($userId)
        ->and($delivery->refresh()->status)->toBe(WebhookDeliveryStatusEnum::Cancelled)
        ->and($report->stores['webhook_endpoints']['anonymised'])->toBe(0)
        ->and($report->stores['webhook_delivery_attempts']['anonymised'])->toBe(0)
        ->and($report->changed())->toBe(1);
});

it('runs for real unless a dry run is asked for', function (): void {
    $userPublicId = (string) Str::uuid();
    erasureEndpoint();
    erasureDelivery('msg_1', $userPublicId);

    $report = app(OutboundEraser::class)->erase('100001', $userPublicId, OutboundEraser::ANONYMISE);

    expect($report->dryRun)->toBeFalse()
        ->and(WebhookDelivery::query()->sole()->status)->toBe(WebhookDeliveryStatusEnum::Cancelled);
});

it('predicts the real counts on a dry run and writes nothing', function (): void {
    Event::fake([SubjectErasedEvent::class]);
    $userId = erasureUserId();
    $userPublicId = (string) Str::uuid();
    $endpoint = erasureEndpoint($userId);
    $delivery = erasureDelivery('msg_1', $userPublicId);

    $dryReport = eraseSubject((string) $userId, $userPublicId, isDryRun: true);

    expect($dryReport->dryRun)->toBeTrue()
        ->and($endpoint->refresh()->created_by)->toBe($userId)
        ->and($delivery->refresh()->status)->toBe(WebhookDeliveryStatusEnum::Pending)
        ->and($delivery->payload)->not->toBeNull();
    Event::assertNotDispatched(SubjectErasedEvent::class);

    expect(eraseSubject((string) $userId, $userPublicId)->stores)->toBe($dryReport->stores);
});

it('announces a real run once, after the commit, and not when the caller rolls back', function (): void {
    Event::fake([SubjectErasedEvent::class]);
    $userPublicId = (string) Str::uuid();
    erasureEndpoint();
    erasureDelivery('msg_1', $userPublicId);

    try {
        DB::transaction(function () use ($userPublicId): void {
            eraseSubject('100001', $userPublicId);

            throw new RuntimeException('The product step failed.');
        });
    } catch (RuntimeException) {
    }

    Event::assertNotDispatched(SubjectErasedEvent::class);
    expect(WebhookDelivery::query()->sole()->status)->toBe(WebhookDeliveryStatusEnum::Pending);

    $report = eraseSubject('100001', $userPublicId);

    Event::assertDispatchedTimes(SubjectErasedEvent::class, 1);
    Event::assertDispatched(SubjectErasedEvent::class, fn (SubjectErasedEvent $event): bool => $event->report === $report);
});

it('refuses an organisation that is not a UUID before it writes, without echoing it', function (): void {
    $userPublicId = (string) Str::uuid();
    erasureEndpoint();
    erasureDelivery('msg_1', $userPublicId);

    expect(fn () => app(OutboundEraser::class)->erase('100001', $userPublicId, OutboundEraser::DELETE, organisationId: 'secret-organisation-identifier'))
        ->toThrow(InvalidArgumentException::class, 'Outbound erasure organisation must be a UUID.')
        ->and(WebhookDelivery::query()->sole()->status)->toBe(WebhookDeliveryStatusEnum::Pending);
});

it('refuses invalid input without echoing it', function (string $mode, string $userPublicId, array $publicIds, array $identifiers, string $message): void {
    expect(fn () => app(OutboundEraser::class)->erase('100001', $userPublicId, $mode, $publicIds, $identifiers))
        ->toThrow(InvalidArgumentException::class, $message);
})->with([
    'unknown mode' => ['purge', '0198c0b6-3c3e-7d3f-9a3e-2f1f3b9b6a11', [], [], 'Unknown outbound erasure mode.'],
    'user public id' => ['delete', 'user-42', [], [], 'Outbound erasure public ids must be UUIDs.'],
    'public id' => ['delete', '0198c0b6-3c3e-7d3f-9a3e-2f1f3b9b6a11', ['0198c0b6-3c3e-7d3f-9a3e-2f1f3b9b6a12', 'key-42'], [], 'Outbound erasure public ids must be UUIDs.'],
    'non-string public id' => ['delete', '0198c0b6-3c3e-7d3f-9a3e-2f1f3b9b6a11', [42], [], 'Outbound erasure public ids must be UUIDs.'],
    'blank identifier' => ['delete', '0198c0b6-3c3e-7d3f-9a3e-2f1f3b9b6a11', [], ['person@example.com', ' '], 'Outbound erasure identifiers must be non-empty strings.'],
    'non-string identifier' => ['delete', '0198c0b6-3c3e-7d3f-9a3e-2f1f3b9b6a11', [], [42], 'Outbound erasure identifiers must be non-empty strings.'],
]);

it('rethrows a database failure without its bindings', function (): void {
    $userPublicId = (string) Str::uuid();
    erasureEndpoint();
    erasureDelivery('msg_1', $userPublicId);
    DB::connection()->beforeExecuting(function (string $query, array $bindings): void {
        throw new QueryException('testing', $query, $bindings, new PDOException('Connection lost.'));
    });

    expect(fn () => eraseSubject('100001', $userPublicId))
        ->toThrow(function (RuntimeException $exception) use ($userPublicId): void {
            expect($exception)->not->toBeInstanceOf(QueryException::class)
                ->and($exception->getMessage())->toBe('Outbound erasure database operation failed.')
                ->not->toContain($userPublicId);
        });
});

it('scrubs the metadata and receiver diagnostics of deliveries about the person', function (): void {
    $userPublicId = (string) Str::uuid();
    erasureEndpoint();
    $metadata = ['customer' => 'customer-4711'];
    $aboutThePerson = erasureDelivery('msg_1', $userPublicId, ['metadata' => $metadata]);
    $someoneElses = erasureDelivery('msg_2', (string) Str::uuid(), ['metadata' => $metadata]);
    $diagnostics = ['response_headers' => ['x-request-id' => 'customer-4711'], 'receiver_request_id' => 'customer-4711', 'metadata' => $metadata];

    foreach ([$aboutThePerson, $someoneElses] as $delivery) {
        $delivery->attempts()->make()->forceFill([
            'attempt' => 1, 'status' => 'failed', 'webhook_timestamp' => 1, 'signature_schemes' => 'v1',
            'attempted_at' => CarbonImmutable::now(), ...$diagnostics,
        ])->save();
    }

    $report = eraseSubject('100001', $userPublicId);

    expect($aboutThePerson->refresh()->metadata)->toBeNull()
        ->and($someoneElses->refresh()->metadata)->toBe($metadata)
        ->and($aboutThePerson->attempts()->sole()->only(array_keys($diagnostics)))
        ->toBe(['response_headers' => null, 'receiver_request_id' => null, 'metadata' => null])
        ->and($someoneElses->attempts()->sole()->only(array_keys($diagnostics)))->toBe($diagnostics)
        ->and($report->stores['webhook_delivery_attempts']['anonymised'])->toBe(1);
});

it('finds a delivery about the person whatever the case of its UUID', function (): void {
    $userPublicId = (string) Str::uuid();
    $apiKeyPublicId = (string) Str::uuid();
    erasureEndpoint();
    $byUserPublicId = erasureDelivery('msg_1', Str::upper($userPublicId));
    $byApiKey = erasureDelivery('msg_2', $apiKeyPublicId);

    eraseSubject('100001', $userPublicId, [Str::upper($apiKeyPublicId)]);

    expect($byUserPublicId->refresh()->status)->toBe(WebhookDeliveryStatusEnum::Cancelled)
        ->and($byApiKey->refresh()->status)->toBe(WebhookDeliveryStatusEnum::Cancelled);
});

it('rethrows a deadlock inside the caller transaction as a concurrency error without bindings', function (): void {
    $userPublicId = (string) Str::uuid();
    erasureEndpoint();
    erasureDelivery('msg_1', $userPublicId);
    DB::connection()->beforeExecuting(function (string $query, array $bindings): void {
        throw new QueryException('testing', $query, $bindings, new PDOException('Deadlock found when trying to get lock', 40001));
    });

    expect(fn () => DB::transaction(fn () => eraseSubject('100001', $userPublicId)))
        ->toThrow(function (DeadlockException $exception) use ($userPublicId): void {
            // The caller's transaction wraps the eraser's sanitised deadlock again.
            expect($exception->getMessage())->not->toContain($userPublicId)->not->toContain('100001')
                ->and($exception->getPrevious())->toBeInstanceOf(WebhookDeliveryConcurrencyException::class)
                ->and($exception->getPrevious()?->getPrevious())->toBeNull();
        });
});

it('announces a committed run even when a transaction on another connection rolls back', function (): void {
    Event::fake([SubjectErasedEvent::class]);
    config()->set('database.connections.secondary', ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
    $userPublicId = (string) Str::uuid();
    erasureEndpoint();
    erasureDelivery('msg_1', $userPublicId);

    try {
        DB::connection('secondary')->transaction(function () use ($userPublicId): void {
            eraseSubject('100001', $userPublicId);

            throw new RuntimeException('The product step failed.');
        });
    } catch (RuntimeException) {
    }

    expect(WebhookDelivery::query()->sole()->status)->toBe(WebhookDeliveryStatusEnum::Cancelled);
    Event::assertDispatchedTimes(SubjectErasedEvent::class, 1);
});

it('locks the deliveries about the person before it scrubs their attempts', function (): void {
    // A worker records an attempt under the delivery's lock: once the eraser
    // holds it, no attempt can slip in between the scrub and the cancel.
    $userPublicId = (string) Str::uuid();
    erasureEndpoint();
    $delivery = erasureDelivery('msg_1', $userPublicId);
    $delivery->attempts()->make()->forceFill([
        'attempt' => 1, 'status' => 'failed', 'webhook_timestamp' => 1, 'signature_schemes' => 'v1',
        'attempted_at' => CarbonImmutable::now(), 'receiver_request_id' => 'customer-4711',
    ])->save();
    $statements = [];
    DB::listen(function ($query) use (&$statements): void {
        // Without identifier quotes, which differ between engines.
        $statements[] = str_replace(['"', '`'], '', $query->sql);
    });

    eraseSubject('100001', $userPublicId);

    $deliveriesLocked = array_key_first(array_filter($statements, fn (string $sql): bool => str_contains($sql, 'from webhook_deliveries') && str_starts_with($sql, 'select')));
    $attemptsScrubbed = array_key_first(array_filter($statements, fn (string $sql): bool => str_starts_with($sql, 'update webhook_delivery_attempts')));

    expect($deliveriesLocked)->not->toBeNull()
        ->and($attemptsScrubbed)->not->toBeNull()
        ->and($deliveriesLocked)->toBeLessThan($attemptsScrubbed);
});

it('reports the same delivery and attempt counts the live erase actually changes', function (): void {
    $userId = erasureUserId();
    $userPublicId = (string) Str::uuid();
    $endpoint = erasureEndpoint($userId);
    $subjectDelivery = erasureDelivery('msg_parity_subject', $userPublicId, ['next_attempt_triggered_by' => $userId]);
    $askedDelivery = erasureDelivery('msg_parity_asked', null, ['next_attempt_triggered_by' => $userId]);
    $otherDelivery = erasureDelivery('msg_parity_other', (string) Str::uuid());

    foreach ([$subjectDelivery, $askedDelivery] as $delivery) {
        $delivery->attempts()->make()->forceFill([
            'attempt' => 1, 'triggered_by' => $userId, 'status' => 'failed', 'webhook_timestamp' => 1,
            'signature_schemes' => 'v1', 'attempted_at' => CarbonImmutable::now(), 'metadata' => ['customer' => 'parity'],
        ])->save();
    }

    $otherDelivery->attempts()->make()->forceFill([
        'attempt' => 1, 'triggered_by' => erasureUserId(), 'status' => 'failed', 'webhook_timestamp' => 1,
        'signature_schemes' => 'v1', 'attempted_at' => CarbonImmutable::now(), 'metadata' => ['customer' => 'other'],
    ])->save();

    $report = eraseSubject((string) $userId, $userPublicId);
    $changedEndpoints = DB::table('webhook_endpoints')->where('id', $endpoint->id)->whereNull('created_by')->count();
    $changedDeliveries = WebhookDelivery::query()
        ->whereIn('id', [$subjectDelivery->id, $askedDelivery->id])
        ->whereNull('next_attempt_triggered_by')
        ->where(function (Builder $matchingDeliveryQuery) use ($subjectDelivery): void {
            $matchingDeliveryQuery->where('id', '!=', $subjectDelivery->id)->orWhereNull('subject_public_id');
        })
        ->count();
    $changedAttempts = DB::table('webhook_delivery_attempts')
        ->whereIn('delivery_id', [$subjectDelivery->id, $askedDelivery->id])
        ->whereNull('triggered_by')
        ->count();

    expect($report->stores['webhook_endpoints']['anonymised'])->toBe($changedEndpoints)
        ->and($report->stores['webhook_deliveries']['anonymised'])->toBe($changedDeliveries)
        ->and($report->stores['webhook_delivery_attempts']['anonymised'])->toBe($changedAttempts)
        ->and($changedEndpoints)->toBe(1)
        ->and($changedDeliveries)->toBe(2)
        ->and($changedAttempts)->toBe(2)
        ->and($otherDelivery->refresh()->subject_public_id)->not->toBeNull()
        ->and($otherDelivery->payload)->not->toBeNull();
});

it('erases a delivery committed after a caller snapshot on mysql and mariadb', function (): void {
    $driverName = DB::connection()->getDriverName();

    if (! in_array($driverName, ['mysql', 'mariadb'], true)) {
        $this->markTestSkipped('Uses InnoDB repeatable-read snapshots.');
    }

    $userPublicId = (string) Str::uuid();
    erasureEndpoint();
    $firstDelivery = erasureDelivery('msg_snapshot_first', $userPublicId);
    $connection = DB::connection();

    while ($connection->transactionLevel() > 0) {
        $connection->commit();
    }

    config()->set('database.connections.outbound_eraser_snapshot', config("database.connections.{$connection->getName()}"));
    $snapshotConnection = DB::connection('outbound_eraser_snapshot');
    $snapshotConnection->statement('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
    $snapshotConnection->beginTransaction();
    $snapshotConnection->table('webhook_deliveries')->where('subject_public_id', strtolower($userPublicId))->count();

    $lateCopy = $firstDelivery->getRawOriginal();
    unset($lateCopy['id']);
    $lateCopy['public_id'] = (string) Str::uuid();
    $lateCopy['event_id'] = 'msg_snapshot_late';
    $lateCopy['subject_public_id'] = strtolower($userPublicId);
    $connection->table('webhook_deliveries')->insert($lateCopy);
    $lateDeliveryId = (int) $connection->table('webhook_deliveries')->where('event_id', 'msg_snapshot_late')->value('id');

    $originalDefault = DB::getDefaultConnection();
    DB::setDefaultConnection('outbound_eraser_snapshot');

    try {
        $report = app(OutboundEraser::class)->erase('100001', $userPublicId, OutboundEraser::ANONYMISE);
        $lateSubject = $snapshotConnection->table('webhook_deliveries')->where('id', $lateDeliveryId)->value('subject_public_id');
        $firstSubject = $snapshotConnection->table('webhook_deliveries')->where('id', $firstDelivery->id)->value('subject_public_id');
    } finally {
        $snapshotConnection->rollBack(0);
        DB::setDefaultConnection($originalDefault);
        DB::purge('outbound_eraser_snapshot');
        DB::table('webhook_delivery_attempts')->delete();
        DB::table('webhook_deliveries')->delete();
        DB::table('webhook_subscriptions')->delete();
        DB::table('webhook_endpoints')->delete();
    }

    expect($report->stores['webhook_deliveries']['anonymised'])->toBe(2)
        ->and($firstSubject)->toBeNull()
        ->and($lateSubject)->toBeNull();
});

it('erases every matching endpoint and delivery when each page holds two rows', function (): void {
    $this->app->instance(CollectionPageSizeData::class, new CollectionPageSizeData(2));
    $userId = erasureUserId();
    $userPublicId = (string) Str::uuid();
    $organisationId = (string) Str::uuid();
    $firstEndpoint = erasureEndpoint($userId);
    $firstEndpoint->forceFill(['organisation_id' => $organisationId])->save();
    $secondEndpoint = erasureEndpoint($userId);
    $secondEndpoint->forceFill(['organisation_id' => $organisationId])->save();
    $thirdEndpoint = erasureEndpoint($userId);
    $thirdEndpoint->forceFill(['organisation_id' => $organisationId])->save();
    $decisiveEndpoint = erasureEndpoint($userId);
    $decisiveEndpoint->forceFill(['organisation_id' => $organisationId])->save();
    app(WebhookDeliveryCoordinator::class)->dispatch(
        new WebhookMessage('msg_paged_erase', 'person.updated', new DateTimeImmutable('2026-11-26 09:00:00'), ['email' => 'person@example.com']),
        subjectPublicId: $userPublicId,
        organisationId: $organisationId,
    );
    $decisiveDelivery = WebhookDelivery::query()->orderByDesc('id')->first();

    $dryReport = app(OutboundEraser::class)->erase((string) $userId, $userPublicId, OutboundEraser::ANONYMISE, organisationId: strtoupper($organisationId), dryRun: true);

    expect($dryReport->stores['webhook_endpoints']['anonymised'])->toBe(4)
        ->and($dryReport->stores['webhook_deliveries']['anonymised'])->toBe(4)
        ->and($decisiveEndpoint->refresh()->created_by)->toBe($userId);

    $report = app(OutboundEraser::class)->erase((string) $userId, $userPublicId, OutboundEraser::ANONYMISE, organisationId: strtoupper($organisationId));

    expect($report->stores['webhook_endpoints']['anonymised'])->toBe(4)
        ->and($report->stores['webhook_deliveries']['anonymised'])->toBe(4)
        ->and($firstEndpoint->refresh()->created_by)->toBeNull()
        ->and($decisiveEndpoint->refresh()->created_by)->toBeNull()
        ->and($decisiveDelivery)->not->toBeNull()
        ->and($decisiveDelivery->refresh()->subject_public_id)->toBeNull()
        ->and($decisiveDelivery->payload)->toBeNull();
});
