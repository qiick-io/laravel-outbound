<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Qiick\Outbound\Contracts\HostResolverContract;
use Qiick\Outbound\Contracts\UserPublicIdResolverContract;
use Qiick\Outbound\Contracts\WebhookSecretResolverContract;
use Qiick\Outbound\Data\CollectionPageSizeData;
use Qiick\Outbound\Delivery\DatabaseDeliveryStore;
use Qiick\Outbound\Delivery\EndpointDisablePolicy;
use Qiick\Outbound\Delivery\WebhookDeliveryCoordinator;
use Qiick\Outbound\Enums\WebhookAttemptStatusEnum;
use Qiick\Outbound\Enums\WebhookAttemptTriggerEnum;
use Qiick\Outbound\Enums\WebhookDeliveryStatusEnum;
use Qiick\Outbound\Enums\WebhookExhaustedReasonEnum;
use Qiick\Outbound\Enums\WebhookRetryPresetEnum;
use Qiick\Outbound\Erasure\OutboundEraser;
use Qiick\Outbound\Events\WebhookDeliveredEvent;
use Qiick\Outbound\Events\WebhookDeliveryFailedEvent;
use Qiick\Outbound\Events\WebhookSignedEvent;
use Qiick\Outbound\Http\OutboundHttpException;
use Qiick\Outbound\Http\OutboundHttpLimits;
use Qiick\Outbound\Http\PinnedHttpClient;
use Qiick\Outbound\Models\WebhookDelivery;
use Qiick\Outbound\Models\WebhookDeliveryAttempt;
use Qiick\Outbound\Models\WebhookEndpoint;
use Qiick\Outbound\Retry\RetryPolicy;
use Qiick\Outbound\Retry\RetrySchedule;
use Qiick\Outbound\Ssrf\RemoteUrlGuard;
use Qiick\Outbound\Testing\FakeHostResolver;
use Qiick\Outbound\Tests\Support\RecordingTransferHandler;
use Qiick\Outbound\Webhooks\SecretRotator;
use Qiick\Outbound\Webhooks\StandardWebhookSigner;
use Qiick\Outbound\Webhooks\StandardWebhookVerifier;
use Qiick\Outbound\Webhooks\WebhookException;
use Qiick\Outbound\Webhooks\WebhookMessage;
use Qiick\Outbound\Webhooks\WebhookSecret;

/*
 * The coordinator over the package tables: retry order and classification,
 * and the 15 s webhook timeout. Every request goes
 * through the package's PinnedHttpClient; the recording transfer handler sits
 * innermost, under the pin, so it sees what really leaves.
 */

beforeEach(function (): void {
    CarbonImmutable::setTestNow('2026-11-23 10:00:00');
    config()->set('outbound.webhooks.retry_jitter_seconds', 0);
    $this->transfer = new RecordingTransferHandler;
    $this->hostResolver = new FakeHostResolver(answers: [
        'hooks.example.com' => ['93.184.216.34'],
        'other.example.com' => ['93.184.216.35'],
        'internal.example.com' => ['127.0.0.1'],
    ]);
    // A fixed clock keeps the chain deadline (30 s) whole for the timeout assertions.
    $this->clock = static fn (): float => 1_000.0;
    $this->app->instance(PinnedHttpClient::class, PinnedHttpClient::forTesting(
        new HttpFactory,
        new RemoteUrlGuard($this->hostResolver),
        $this->app->make(OutboundHttpLimits::class),
        $this->clock,
        $this->transfer,
    ));
});

afterEach(function (): void {
    CarbonImmutable::setTestNow();
});

/**
 * @param  array<string, mixed>  $attributes
 * @param  list<string>  $eventTypes
 */
function deliveryEndpoint(array $attributes = [], array $eventTypes = ['invoice.paid'], bool $hasSecret = true): WebhookEndpoint
{
    $endpoint = (new WebhookEndpoint)->forceFill(['url' => 'https://hooks.example.com/receive', ...$attributes]);
    $endpoint->save();

    foreach ($eventTypes as $eventType) {
        $endpoint->subscriptions()->create(['event_type' => $eventType]);
    }

    if ($hasSecret) {
        app(SecretRotator::class)->issue($endpoint);
    }

    return $endpoint;
}

function invoicePaidMessage(string $messageId = 'msg_2KWPBgLlAfxdpx2AI54pPJ85f4W'): WebhookMessage
{
    return new WebhookMessage(
        id: $messageId,
        type: 'invoice.paid',
        timestamp: new DateTimeImmutable('2026-11-23 09:59:00', new DateTimeZone('UTC')),
        data: ['invoice' => 'inv_1', 'amount' => 4200],
    );
}

function coordinator(): WebhookDeliveryCoordinator
{
    return app(WebhookDeliveryCoordinator::class);
}

function onlyDelivery(): WebhookDelivery
{
    return WebhookDelivery::query()->sole();
}

/** The product's own scope column, of the given Blueprint type. */
function useScopeColumn(string $columnType): void
{
    Schema::table('webhook_endpoints', function (Blueprint $table) use ($columnType): void {
        $table->{$columnType}('project_id')->nullable();
    });
    config()->set('outbound.webhooks.scope_column', 'project_id');
    // Boot built the store already (to check the payload retention).
    app()->forgetInstance(DatabaseDeliveryStore::class);
    app()->forgetInstance(WebhookDeliveryCoordinator::class);
}

it('checks the encoded webhook byte limit before persisting a delivery', function (bool $isOversized): void {
    $message = invoicePaidMessage();
    config()->set('outbound.webhooks.max_payload_bytes', strlen($message->toPayloadJson()) - (int) $isOversized);
    deliveryEndpoint();

    if ($isOversized) {
        expect(fn () => coordinator()->dispatch($message))->toThrow(WebhookException::class, 'payload exceeds')
            ->and(WebhookDelivery::query()->count())->toBe(0);
    } else {
        expect(coordinator()->dispatch($message)->sole()->payload)->toBe($message->toPayloadJson());
    }
})->with(['one byte over' => true, 'exact size' => false]);

it('backs off and exhausts when resolution repeatedly outlasts the claim', function (): void {
    $endpoint = deliveryEndpoint(['max_attempts' => 2]);
    $resolver = new class implements HostResolverContract
    {
        public function resolve(string $host): array
        {
            CarbonImmutable::setTestNow(CarbonImmutable::now('UTC')->addSeconds(91));

            return ['93.184.216.34'];
        }
    };
    $this->app->instance(PinnedHttpClient::class, PinnedHttpClient::forTesting(
        new HttpFactory, new RemoteUrlGuard($resolver), app(OutboundHttpLimits::class), $this->clock, $this->transfer,
    ));
    coordinator()->dispatch(invoicePaidMessage());

    expect(coordinator()->work(1))->toBe(1);
    $delivery = onlyDelivery();
    $attempt = WebhookDeliveryAttempt::query()->sole();

    expect($attempt->status)->toBe(WebhookAttemptStatusEnum::Refused)
        ->and($attempt->error_code)->toBe('dns')
        ->and($delivery->next_attempt_at?->greaterThan(CarbonImmutable::now('UTC')))->toBeTrue()
        ->and(coordinator()->work(1))->toBe(0);

    CarbonImmutable::setTestNow($delivery->next_attempt_at);

    expect(coordinator()->work(1))->toBe(1)
        ->and($delivery->refresh()->status)->toBe(WebhookDeliveryStatusEnum::Exhausted)
        ->and($delivery->attempts_count)->toBe(2)
        ->and($endpoint->refresh()->consecutive_failures)->toBe(0)
        ->and($this->transfer->requests)->toBeEmpty();
});

it('creates one pending delivery per active endpoint subscribed to the type or to every type', function (): void {
    $exact = deliveryEndpoint();
    $wildcard = deliveryEndpoint(eventTypes: ['*']);
    deliveryEndpoint(eventTypes: ['invoice.voided']);
    deliveryEndpoint(['is_active' => false]);
    deliveryEndpoint()->delete();
    $message = invoicePaidMessage();

    $deliveries = coordinator()->dispatch($message);
    $delivery = $deliveries->firstWhere('endpoint_id', $exact->id);

    expect($deliveries->pluck('endpoint_id')->sort()->values()->all())->toBe([$exact->id, $wildcard->id])
        ->and(WebhookDelivery::query()->count())->toBe(2)
        ->and($delivery?->event_id)->toBe('msg_2KWPBgLlAfxdpx2AI54pPJ85f4W')
        ->and($delivery?->event_type)->toBe('invoice.paid')
        ->and($delivery?->occurred_at?->toDateTimeString())->toBe('2026-11-23 09:59:00')
        ->and($delivery?->payload_version)->toBe('1')
        ->and($delivery?->payload)->toBe($message->toPayloadJson())
        ->and($delivery?->payload_hash)->toBe('sha256:'.hash('sha256', $message->toPayloadJson()))
        ->and($delivery?->status)->toBe(WebhookDeliveryStatusEnum::Pending)
        ->and($delivery?->max_attempts)->toBe(10)
        ->and($delivery?->next_attempt_at?->toDateTimeString())->toBe('2026-11-23 10:00:00')
        ->and($delivery?->fresh()?->status)->toBe(WebhookDeliveryStatusEnum::Pending);
});

it('fans an event out to the last matching endpoint when each page holds two rows', function (): void {
    $this->app->instance(CollectionPageSizeData::class, new CollectionPageSizeData(2));
    $this->app->forgetInstance(DatabaseDeliveryStore::class);
    $this->app->forgetInstance(WebhookDeliveryCoordinator::class);
    $firstEndpoint = deliveryEndpoint();
    $secondEndpoint = deliveryEndpoint();
    $decisiveEndpoint = deliveryEndpoint();
    $endpointReads = [];
    DB::listen(function (object $query) use (&$endpointReads): void {
        $unquotedStatement = strtolower(str_replace(['"', '`'], '', $query->sql));

        if (preg_match('/^\s*select/i', $unquotedStatement) !== 1) {
            return;
        }

        if (! str_contains($unquotedStatement, 'from webhook_endpoints')) {
            return;
        }

        if (preg_match('/\b(?:max|count)\s*\(/i', $unquotedStatement) === 1) {
            return;
        }

        $endpointReads[] = $unquotedStatement;
    });

    $deliveries = coordinator()->dispatch(invoicePaidMessage());

    expect($deliveries)->toHaveCount(3)
        ->and($deliveries->pluck('endpoint_id')->all())->toBe([$firstEndpoint->id, $secondEndpoint->id, $decisiveEndpoint->id])
        ->and(WebhookDelivery::query()->where('endpoint_id', $decisiveEndpoint->id)->exists())->toBeTrue()
        ->and($endpointReads)->not->toBeEmpty()
        ->and(count($endpointReads))->toBeGreaterThan(1);

    foreach ($endpointReads as $endpointRead) {
        expect($endpointRead)->toContain('limit');
    }
});

it('snapshots max attempts from the endpoint, its preset, or the configured preset', function (): void {
    config()->set('outbound.webhooks.retry_preset', 'short');
    $this->app->forgetInstance(WebhookDeliveryCoordinator::class);
    $configured = deliveryEndpoint();
    $standard = deliveryEndpoint(['retry_preset' => 'standard', 'payload_version' => '2']);
    $explicit = deliveryEndpoint(['max_attempts' => 3]);
    $unknownPreset = deliveryEndpoint(['retry_preset' => 'nightly']);

    coordinator()->dispatch(invoicePaidMessage());
    $deliveryOf = fn (WebhookEndpoint $endpoint): WebhookDelivery => WebhookDelivery::query()->where('endpoint_id', $endpoint->id)->sole();

    expect($deliveryOf($configured)->max_attempts)->toBe(4)
        ->and($deliveryOf($standard)->max_attempts)->toBe(10)
        ->and($deliveryOf($standard)->payload_version)->toBe('2')
        ->and($deliveryOf($explicit)->max_attempts)->toBe(3)
        ->and($deliveryOf($unknownPreset)->max_attempts)->toBe(4);
});

it('dispatches an event once per endpoint, even when asked twice', function (): void {
    deliveryEndpoint();

    $first = coordinator()->dispatch(invoicePaidMessage());
    $second = coordinator()->dispatch(invoicePaidMessage());

    expect($first)->toHaveCount(1)
        ->and($second)->toHaveCount(0)
        ->and(WebhookDelivery::query()->count())->toBe(1);
});

it('fails dispatch when the beta endpoint table has no organisation column', function (?string $organisationId): void {
    deliveryEndpoint();
    Schema::table('webhook_endpoints', function (Blueprint $table): void {
        $table->dropIndex(['organisation_id']);
        $table->dropColumn('organisation_id');
    });

    expect(fn () => coordinator()->dispatch(invoicePaidMessage(), organisationId: $organisationId))
        ->toThrow(QueryException::class, 'organisation_id');
})->with(['instance event' => [null], 'organisation event' => ['aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee']]);

it('fails dispatch when the configured product scope column is missing', function (): void {
    deliveryEndpoint();
    config()->set('outbound.webhooks.scope_column', 'project_id');
    $this->app->forgetInstance(DatabaseDeliveryStore::class);
    $this->app->forgetInstance(WebhookDeliveryCoordinator::class);

    expect(fn () => coordinator()->dispatch(invoicePaidMessage()))->toThrow(QueryException::class, 'project_id');
});

it('preserves pending beta.5 deliveries after a product-owned schema upgrade', function (): void {
    $driverName = Schema::getConnection()->getDriverName();

    if (in_array($driverName, ['mysql', 'mariadb'], true)) {
        // MySQL-family DDL auto-commits. End the harness transaction before DDL
        // so the dispatch and worker can start their own transactions normally.
        DB::select('select 1');
        DB::rollBack();
    }

    // Reverse the webhook schema changes since v0.2.0-beta.5 (5b68eab).
    // SQLite's Laravel grammar already uses unbounded varchar for CHAR(64).
    Schema::table('webhook_endpoints', function (Blueprint $table): void {
        $table->dropIndex(['organisation_id']);
        $table->dropColumn('organisation_id');
        $table->string('legacy_profile', 64)->nullable();
        $table->string('account_key')->nullable();
    });
    Schema::table('webhook_deliveries', function (Blueprint $table): void {
        $table->dropIndex(['organisation_id', 'subject_public_id']);
        $table->dropColumn('organisation_id');
    });

    if ($driverName !== 'sqlite') {
        Schema::table('webhook_deliveries', function (Blueprint $table): void {
            $table->char('payload_hash', 64)->nullable()->change();
        });
    }

    $headers = ['X-Upgrade-Fixture' => 'beta'];
    $endpoint = deliveryEndpoint(['account_key' => 'product-owned'], hasSecret: false);
    DB::table('webhook_endpoints')->where('id', $endpoint->id)->update(['headers' => Crypt::encryptString(json_encode($headers, JSON_THROW_ON_ERROR))]);
    $secret = app(SecretRotator::class)->issue($endpoint);
    DB::table('webhook_endpoint_secrets')->where('id', $secret->id)->update(['secret' => Crypt::encryptString($secret->secret)]);
    $legacyEndpoint = deliveryEndpoint(['legacy_profile' => 'product-legacy'], eventTypes: [], hasSecret: false);
    $message = invoicePaidMessage('msg_beta');
    $payload = $message->toPayloadJson();
    $deliveryId = DB::table('webhook_deliveries')->insertGetId([
        'public_id' => (string) Str::uuid(), 'endpoint_id' => $endpoint->id,
        'event_id' => $message->id, 'event_type' => $message->type, 'occurred_at' => $message->timestamp,
        'payload_version' => '1', 'max_attempts' => 3, 'attempts_count' => 1, 'next_attempt_at' => now(),
        'payload' => Crypt::encryptString($payload), 'payload_hash' => hash('sha256', $payload),
        'payload_bytes' => strlen($payload), 'payload_expires_at' => now()->addDay(),
        'created_at' => now(), 'updated_at' => now(),
    ]);
    $delivery = WebhookDelivery::query()->findOrFail($deliveryId);
    $delivery->attempts()->make()->forceFill([
        'attempt' => 1, 'status' => 'failed', 'webhook_timestamp' => now()->timestamp,
        'signature_schemes' => 'v1', 'attempted_at' => now(),
    ])->save();
    $readRows = static fn (string $table): array => DB::table($table)->orderBy('id')->get()
        ->map(static fn (object $row): array => Arr::except((array) $row, 'organisation_id'))->all();
    $tableNames = ['webhook_endpoints', 'webhook_endpoint_secrets', 'webhook_subscriptions', 'webhook_deliveries', 'webhook_delivery_attempts'];
    $betaRows = array_map($readRows, $tableNames);

    // A database that never ran the migration of the conversion record.
    Schema::drop('webhook_encryption_conversions');
    DB::table('migrations')->where('migration', 'like', '%webhook_encryption_conversions%')->delete();
    $this->artisan('migrate')->assertSuccessful();
    expect(DB::table('webhook_encryption_conversions')->exists())->toBeFalse();
    $check = $this->artisan('outbound:check')->assertFailed();
    $check->expectsOutputToContain('webhook_endpoints.organisation_id');

    if ($driverName !== 'sqlite') {
        $check->expectsOutputToContain('database: column webhook_deliveries.payload_hash must be VARCHAR(160)');
    }

    $check->run();

    // A product that retains its beta rows owns this schema transition.
    Schema::table('webhook_endpoints', function (Blueprint $table): void {
        $table->uuid('organisation_id')->nullable()->index();
    });
    Schema::table('webhook_deliveries', function (Blueprint $table): void {
        $table->uuid('organisation_id')->nullable();
        $table->index(['organisation_id', 'subject_public_id']);
    });

    if ($driverName !== 'sqlite') {
        Schema::table('webhook_deliveries', function (Blueprint $table): void {
            $table->string('payload_hash', 160)->nullable()->change();
        });
    }

    $this->artisan('outbound:check')
        ->expectsOutputToContain('webhook_deliveries.payload holds rows in a legacy encryption format')
        ->assertFailed();
    config()->set('outbound.encryption.should_accept_legacy', true);
    $this->artisan('outbound:check')->assertSuccessful();

    expect(array_map($readRows, $tableNames))->toEqual($betaRows)
        ->and($delivery->refresh()->organisation_id)->toBeNull()
        ->and($endpoint->refresh()->organisation_id)->toBeNull()
        ->and($legacyEndpoint->refresh()->getRawOriginal('legacy_profile'))->toBe('product-legacy');

    $this->artisan('outbound:reencrypt')->assertSuccessful();
    config()->set('outbound.encryption.should_accept_legacy', false);
    $this->artisan('outbound:check')->assertSuccessful();

    expect(coordinator()->work(1))->toBe(1)
        ->and($delivery->refresh()->status)->toBe(WebhookDeliveryStatusEnum::Delivered)
        ->and($delivery->attempts()->count())->toBe(2)
        ->and((string) $this->transfer->requests[0]->getBody())->toBe($payload)
        ->and($this->transfer->requests[0]->getHeaderLine('X-Upgrade-Fixture'))->toBe('beta');

    $organisationId = (string) Str::uuid();
    $endpoint->forceFill(['organisation_id' => $organisationId])->save();
    $newDelivery = coordinator()->dispatch(invoicePaidMessage('msg_after_upgrade'), organisationId: $organisationId)->sole();

    expect($newDelivery->refresh()->organisation_id)->toBe($organisationId)
        ->and($endpoint->refresh()->organisation_id)->toBe($organisationId)
        ->and($delivery->refresh()->organisation_id)->toBeNull()
        ->and($newDelivery->payload_hash)->toStartWith('sha256:')->toHaveLength(71);
});

it('fans out only to the given scope when the product names a scope column', function (): void {
    Schema::table('webhook_endpoints', function (Blueprint $table): void {
        $table->string('project_id')->nullable();
    });
    config()->set('outbound.webhooks.scope_column', 'project_id');
    // Boot built the store already (to check the payload retention).
    $this->app->forgetInstance(DatabaseDeliveryStore::class);
    $this->app->forgetInstance(WebhookDeliveryCoordinator::class);
    $inScope = deliveryEndpoint(['project_id' => 'p1']);
    deliveryEndpoint(['project_id' => 'p2']);
    $instanceLevel = deliveryEndpoint();

    expect(coordinator()->dispatch(invoicePaidMessage('msg_a'), 'p1')->pluck('endpoint_id')->all())->toBe([$inScope->id])
        ->and(coordinator()->dispatch(invoicePaidMessage('msg_b'))->pluck('endpoint_id')->all())->toBe([$instanceLevel->id]);
});

/*
 * MySQL and MariaDB read a string compared with a number by its leading
 * digits: the UUID 019b… would reach the endpoints of project 19.
 */
it('refuses a scope that is not an integer when the scope column is numeric', function (string $columnType, string $scope): void {
    useScopeColumn($columnType);
    deliveryEndpoint(['project_id' => 19]);
    deliveryEndpoint(['project_id' => 1]);
    $refusal = null;

    try {
        coordinator()->dispatch(invoicePaidMessage(), scope: $scope);
    } catch (InvalidArgumentException $exception) {
        $refusal = $exception->getMessage();
    }

    expect($refusal)->toBe('The webhook scope must be an integer: webhook_endpoints.project_id is a numeric column. Pass the value that column stores.')
        ->and(WebhookDelivery::query()->count())->toBe(0);
})->with(['unsignedBigInteger', 'integer', 'decimal'])->with([
    'a UUID' => '019b3f2e-7c1a-7d55-9e0a-3b6f0c2d4e5f',
    'digits then text' => '19abc',
    'a leading zero' => '019',
    'a leading space' => ' 19',
    'an exponent' => '1.9e1',
    'nothing' => '',
]);

it('reaches only the endpoints of an integer scope', function (): void {
    useScopeColumn('unsignedBigInteger');
    $inScope = deliveryEndpoint(['project_id' => 19]);
    deliveryEndpoint(['project_id' => 1]);
    $instanceLevel = deliveryEndpoint();

    expect(coordinator()->dispatch(invoicePaidMessage('msg_a'), scope: '19')->pluck('endpoint_id')->all())->toBe([$inScope->id])
        ->and(coordinator()->dispatch(invoicePaidMessage('msg_b'))->pluck('endpoint_id')->all())->toBe([$instanceLevel->id]);
});

it('compares a text or UUID scope column with the whole scope', function (string $columnType, string $scope, string $otherScope): void {
    useScopeColumn($columnType);
    $inScope = deliveryEndpoint(['project_id' => $scope]);
    deliveryEndpoint(['project_id' => $otherScope]);

    expect(coordinator()->dispatch(invoicePaidMessage(), scope: $scope)->pluck('endpoint_id')->all())->toBe([$inScope->id]);
})->with([
    'digits in a string column' => ['string', '019', '19'],
    'a UUID column' => ['uuid', '019b3f2e-7c1a-7d55-9e0a-3b6f0c2d4e5f', '019b3f2e-7c1a-7d55-9e0a-3b6f0c2d4e60'],
]);

it('redelivers a delivery taken from a listing under strict models', function (): void {
    deliveryEndpoint();
    coordinator()->dispatch(invoicePaidMessage('msg_a'));
    coordinator()->dispatch(invoicePaidMessage('msg_b'));
    coordinator()->work(50);
    Model::shouldBeStrict();

    try {
        // Only a listing of several models refuses to load a relation lazily.
        $listed = WebhookDelivery::query()->orderBy('id')->get();

        expect(coordinator()->redeliver($listed->firstOrFail()))->toBeTrue();
    } finally {
        Model::shouldBeStrict(false);
    }
});

it('refuses a scope when no scope column is configured, so a product never believes it scoped', function (): void {
    deliveryEndpoint();

    coordinator()->dispatch(invoicePaidMessage(), 'p1');
})->throws(InvalidArgumentException::class, 'A webhook scope needs outbound.webhooks.scope_column.');

it('signs the stored body with every signing secret and posts it through the pinned client', function (): void {
    $endpoint = deliveryEndpoint(['headers' => [
        'X-Tenant' => 'acme',
        'Webhook-Id' => 'msg_forged',
        'WEBHOOK-TIMESTAMP' => '1',
        'Webhook-Signature' => 'forged',
        'content-type' => 'text/plain',
        'Content-Length' => '1',
        'Transfer-Encoding' => 'chunked',
        'Connection' => 'close',
        'Expect' => '100-continue',
        'TE' => 'trailers',
        'Upgrade' => 'h2c',
        'Proxy-Authorization' => 'Basic Zm9vOmJhcg==',
    ]]);
    $oldSecret = $endpoint->secrets()->sole();
    $newSecret = app(SecretRotator::class)->rotate($endpoint);
    coordinator()->dispatch(invoicePaidMessage());

    expect(coordinator()->work(50))->toBe(1);

    $request = $this->transfer->requests[0];
    $rawBody = (string) $request->getBody();
    $verify = fn (string $secret) => app(StandardWebhookVerifier::class)->verify(
        $rawBody,
        $request->getHeaderLine('webhook-id'),
        $request->getHeaderLine('webhook-timestamp'),
        $request->getHeaderLine('webhook-signature'),
        [WebhookSecret::parse($secret)],
        new DateTimeImmutable('2026-11-23 10:00:00'),
        dedupeScope: 'test-'.$secret,
    );

    expect($request->getMethod())->toBe('POST')
        ->and((string) $request->getUri())->toBe('https://hooks.example.com/receive')
        ->and($rawBody)->toBe(invoicePaidMessage()->toPayloadJson())
        ->and($request->getHeaderLine('webhook-id'))->toBe('msg_2KWPBgLlAfxdpx2AI54pPJ85f4W')
        ->and($request->getHeaderLine('webhook-timestamp'))->toBe('1795428000')
        ->and($request->getHeader('webhook-id'))->toHaveCount(1)
        ->and($request->getHeader('webhook-timestamp'))->toHaveCount(1)
        ->and($request->getHeader('webhook-signature'))->toHaveCount(1)
        ->and($request->getHeaderLine('content-type'))->toBe('application/json')
        ->and($request->getHeaderLine('x-tenant'))->toBe('acme')
        ->and($request->getHeader('content-length'))->toBe([(string) strlen($rawBody)])
        ->and(array_filter(['transfer-encoding', 'connection', 'expect', 'te', 'upgrade', 'proxy-authorization'], $request->hasHeader(...)))->toBe([])
        ->and($this->transfer->transportOptions[0]['curl'][CURLOPT_CONNECT_TO])->toBe(['::93.184.216.34:443'])
        ->and($this->transfer->transportOptions[0]['allow_redirects'])->toBeFalse()
        ->and(fn () => $verify((string) $oldSecret->secret))->not->toThrow(Throwable::class)
        ->and(fn () => $verify((string) $newSecret->secret))->not->toThrow(Throwable::class);
});

it('records a delivered attempt and resets the endpoint failure streak', function (): void {
    $endpoint = deliveryEndpoint();
    $endpoint->forceFill(['consecutive_failures' => 4, 'failing_since' => '2026-11-22 10:00:00', 'last_failure_at' => '2026-11-23 09:00:00'])->save();
    $this->transfer->respond(204, [
        'Content-Type' => 'text/plain',
        'Retry-After' => '30',
        'X-Request-Id' => 'req-'.str_repeat('r', 76),
        'Date' => 'Mon, 23 Nov 2026 10:00:00 GMT',
        'Set-Cookie' => 'session=secret',
        'X-Internal' => 'nope',
    ], 'thanks');
    coordinator()->dispatch(invoicePaidMessage());

    coordinator()->work(50);
    $delivery = onlyDelivery();
    $attempt = WebhookDeliveryAttempt::query()->sole();
    $endpoint->refresh();

    expect($delivery->status)->toBe(WebhookDeliveryStatusEnum::Delivered)
        ->and($delivery->attempts_count)->toBe(1)
        ->and($delivery->delivered_at?->toDateTimeString())->toBe('2026-11-23 10:00:00')
        ->and($delivery->last_attempt_at?->toDateTimeString())->toBe('2026-11-23 10:00:00')
        ->and($delivery->last_http_status)->toBe(204)
        ->and($delivery->last_error)->toBeNull()
        ->and($delivery->next_attempt_at)->toBeNull()
        ->and($delivery->claimed_until)->toBeNull()
        ->and($attempt->attempt)->toBe(1)
        ->and($attempt->trigger)->toBe(WebhookAttemptTriggerEnum::Schedule)
        ->and($attempt->status)->toBe(WebhookAttemptStatusEnum::Delivered)
        ->and($attempt->http_status)->toBe(204)
        ->and($attempt->error_code)->toBeNull()
        ->and($attempt->webhook_timestamp)->toBe(1_795_428_000)
        ->and($attempt->signature_schemes)->toBe('v1')
        ->and($attempt->secret_public_ids)->toBe([$endpoint->secrets()->sole()->public_id])
        ->and($attempt->retry_after_seconds)->toBe(30)
        // toEqual: MySQL's JSON type reorders object keys.
        ->and($attempt->response_headers)->toEqual([
            'content-type' => 'text/plain',
            'retry-after' => '30',
            'x-request-id' => 'req-'.str_repeat('r', 76),
            'date' => 'Mon, 23 Nov 2026 10:00:00 GMT',
        ])
        ->and($attempt->receiver_request_id)->toBe('req-'.str_repeat('r', 76))
        ->and($attempt->response_bytes)->toBe(6)
        ->and($attempt->duration_ms)->toBeGreaterThanOrEqual(0)
        ->and($attempt->attempted_at->toDateTimeString())->toBe('2026-11-23 10:00:00')
        ->and($attempt->next_attempt_at)->toBeNull()
        ->and($endpoint->consecutive_failures)->toBe(0)
        ->and($endpoint->failing_since)->toBeNull()
        ->and($endpoint->last_success_at?->toDateTimeString())->toBe('2026-11-23 10:00:00')
        ->and($endpoint->last_failure_at?->toDateTimeString())->toBe('2026-11-23 09:00:00');
});

it('never stores the body of a failed answer, which may reflect the request or the receiver data (S6)', function (): void {
    deliveryEndpoint();
    $this->transfer->respond(500, ['Content-Type' => 'text/plain'], 'Unknown customer Ada Lovelace');
    coordinator()->dispatch(invoicePaidMessage());

    coordinator()->work(50);
    $attempt = WebhookDeliveryAttempt::query()->sole();

    expect($attempt->http_status)->toBe(500)
        ->and(json_encode($attempt->getAttributes(), JSON_THROW_ON_ERROR))->not->toContain('Ada Lovelace')
        ->and((string) $attempt->error_message)->not->toContain('Ada')
        ->and((string) onlyDelivery()->last_error)->not->toContain('Ada');
});

it('schedules a failed attempt on the Standard Webhooks delays and counts the failure streak', function (): void {
    $endpoint = deliveryEndpoint();
    $this->transfer->respond(500)->respond(500);
    coordinator()->dispatch(invoicePaidMessage());

    coordinator()->work(50);
    $afterFirst = onlyDelivery();
    CarbonImmutable::setTestNow('2026-11-23 10:00:05');
    coordinator()->work(50);
    $afterSecond = onlyDelivery();
    $attempts = WebhookDeliveryAttempt::query()->orderBy('attempt')->get();
    $endpoint->refresh();

    expect($afterFirst->status)->toBe(WebhookDeliveryStatusEnum::Pending)
        ->and($afterFirst->next_attempt_at?->toDateTimeString())->toBe('2026-11-23 10:00:05')
        ->and($afterFirst->last_http_status)->toBe(500)
        ->and($afterFirst->last_error)->toBe('HTTP 500')
        ->and($afterSecond->attempts_count)->toBe(2)
        ->and($afterSecond->next_attempt_at?->toDateTimeString())->toBe('2026-11-23 10:05:05')
        ->and($attempts->pluck('attempt')->all())->toBe([1, 2])
        ->and($attempts[0]->status)->toBe(WebhookAttemptStatusEnum::Failed)
        ->and($attempts[0]->error_code)->toBe('http_status')
        ->and($attempts[0]->error_message)->toBe('HTTP 500')
        ->and($attempts[0]->next_attempt_at?->toDateTimeString())->toBe('2026-11-23 10:00:05')
        ->and($endpoint->consecutive_failures)->toBe(2)
        ->and($endpoint->failing_since?->toDateTimeString())->toBe('2026-11-23 10:00:00')
        ->and($endpoint->last_failure_at?->toDateTimeString())->toBe('2026-11-23 10:00:05')
        ->and($endpoint->last_success_at)->toBeNull();
});

it('does not send a delivery before it is due', function (): void {
    deliveryEndpoint();
    $this->transfer->respond(500);
    coordinator()->dispatch(invoicePaidMessage());
    coordinator()->work(50);

    CarbonImmutable::setTestNow('2026-11-23 10:00:04');

    expect(coordinator()->work(50))->toBe(0)
        ->and($this->transfer->requests)->toHaveCount(1);
});

it('waits at least the Retry-After of a 503', function (): void {
    deliveryEndpoint();
    $this->transfer->respond(503, ['Retry-After' => '120']);
    coordinator()->dispatch(invoicePaidMessage());

    coordinator()->work(50);

    expect(onlyDelivery()->next_attempt_at?->toDateTimeString())->toBe('2026-11-23 10:02:00')
        ->and(WebhookDeliveryAttempt::query()->sole()->retry_after_seconds)->toBe(120);
});

it('waits from receipt only for a positive Retry-After on an overload response', function (int $status, ?string $retryAfter, string $nextAttemptAt): void {
    deliveryEndpoint();
    $this->transfer->respond($status, $retryAfter === null ? [] : ['Retry-After' => $retryAfter]);
    $this->app->instance(PinnedHttpClient::class, PinnedHttpClient::forTesting(
        new HttpFactory,
        new RemoteUrlGuard($this->hostResolver),
        $this->app->make(OutboundHttpLimits::class),
        $this->clock,
        function ($request, array $options) {
            CarbonImmutable::setTestNow('2026-11-23 10:00:07.250');

            return ($this->transfer)($request, $options);
        },
    ));
    coordinator()->dispatch(invoicePaidMessage());

    expect(coordinator()->work(1))->toBe(1)
        ->and(onlyDelivery()->next_attempt_at?->toDateTimeString())->toBe($nextAttemptAt);
})->with([
    'full delay from fractional receipt time' => [503, '120', '2026-11-23 10:02:08'],
    'shortest positive floor' => [503, '1', '2026-11-23 10:00:13'],
    'zero delay' => [503, '0', '2026-11-23 10:00:05'],
    'missing delay' => [503, null, '2026-11-23 10:00:05'],
    'ordinary failure status' => [500, '120', '2026-11-23 10:00:05'],
]);

it('exhausts a Retry-After beyond the 30 day ceiling without shortening it', function (int $configuredCap, string $retryAfter): void {
    config()->set('outbound.webhooks.retry_after_cap_seconds', $configuredCap);
    deliveryEndpoint();
    $this->transfer->respond(503, ['Retry-After' => $retryAfter]);
    coordinator()->dispatch(invoicePaidMessage());

    expect(coordinator()->work(1))->toBe(1)
        ->and(onlyDelivery()->exhausted_reason)->toBe(WebhookExhaustedReasonEnum::RetryAfterExceedsCap)
        ->and(onlyDelivery()->next_attempt_at)->toBeNull();
})->with([
    'decimal delay over the configured cap' => [RetrySchedule::maxDelaySeconds(), '2592001'],
    'HTTP-date over the hard ceiling' => [PHP_INT_MAX, 'Thu, 24 Dec 2026 10:00:00 GMT'],
]);

it('stops automatic retries when Retry-After exceeds the cap, and on 410 Gone', function (int $httpStatus, array $headers, WebhookExhaustedReasonEnum $reason, string $errorCode): void {
    config()->set('outbound.webhooks.retry_after_cap_seconds', 3600);
    $this->app->forgetInstance(WebhookDeliveryCoordinator::class);
    deliveryEndpoint();
    $this->transfer->respond($httpStatus, $headers);
    coordinator()->dispatch(invoicePaidMessage());

    coordinator()->work(50);
    $delivery = onlyDelivery();

    expect($delivery->status)->toBe(WebhookDeliveryStatusEnum::Exhausted)
        ->and($delivery->exhausted_reason)->toBe($reason)
        ->and($delivery->next_attempt_at)->toBeNull()
        ->and($delivery->claimed_until)->toBeNull()
        ->and(WebhookDeliveryAttempt::query()->sole()->error_code)->toBe($errorCode);
})->with([
    'Retry-After above the cap' => [429, ['Retry-After' => '3601'], WebhookExhaustedReasonEnum::RetryAfterExceedsCap, 'http_status'],
    '410 Gone' => [410, [], WebhookExhaustedReasonEnum::Gone, 'gone'],
]);

it('stops after the last attempt', function (): void {
    deliveryEndpoint(['max_attempts' => 2]);
    $this->transfer->respond(500)->respond(500);
    coordinator()->dispatch(invoicePaidMessage());
    coordinator()->work(50);
    CarbonImmutable::setTestNow('2026-11-23 10:00:05');

    coordinator()->work(50);

    expect(onlyDelivery()->status)->toBe(WebhookDeliveryStatusEnum::Exhausted)
        ->and(onlyDelivery()->exhausted_reason)->toBe(WebhookExhaustedReasonEnum::MaxAttempts)
        ->and(WebhookDeliveryAttempt::query()->count())->toBe(2);
});

it('never follows a redirect: a 3xx is a failure', function (): void {
    deliveryEndpoint();
    $this->transfer->respond(302, ['Location' => 'https://other.example.com/']);
    coordinator()->dispatch(invoicePaidMessage());

    coordinator()->work(50);

    expect($this->transfer->requests)->toHaveCount(1)
        ->and(onlyDelivery()->status)->toBe(WebhookDeliveryStatusEnum::Pending)
        ->and(WebhookDeliveryAttempt::query()->sole()->http_status)->toBe(302);
});

it('records a connection error as a failure without an HTTP status', function (): void {
    deliveryEndpoint();
    $this->transfer->failToConnect();
    coordinator()->dispatch(invoicePaidMessage());

    coordinator()->work(50);
    $attempt = WebhookDeliveryAttempt::query()->sole();

    expect($attempt->status)->toBe(WebhookAttemptStatusEnum::Failed)
        ->and($attempt->http_status)->toBeNull()
        ->and($attempt->error_code)->toBe('connection')
        ->and($attempt->error_message)->toBe('Outbound request failed: connection error.')
        ->and(onlyDelivery()->last_http_status)->toBeNull()
        ->and(onlyDelivery()->next_attempt_at?->toDateTimeString())->toBe('2026-11-23 10:00:05');
});

it('refuses an attempt the guard or the signer stops, sends nothing, and retries it on the schedule', function (array $endpointAttributes, bool $hasSecret, string $errorCode, string $errorMessage): void {
    // Signed attempts record their secrets even when the guard stops them.
    $endpoint = deliveryEndpoint($endpointAttributes, hasSecret: $hasSecret);
    coordinator()->dispatch(invoicePaidMessage());

    coordinator()->work(50);
    $attempt = WebhookDeliveryAttempt::query()->sole();

    expect($this->transfer->requests)->toBe([])
        ->and($attempt->status)->toBe(WebhookAttemptStatusEnum::Refused)
        ->and($attempt->error_code)->toBe($errorCode)
        ->and($attempt->error_message)->toBe($errorMessage)
        ->and($attempt->secret_public_ids)->toBe($hasSecret ? [$endpoint->secrets()->sole()->public_id] : null)
        ->and(onlyDelivery()->status)->toBe(WebhookDeliveryStatusEnum::Pending)
        ->and(onlyDelivery()->next_attempt_at?->toDateTimeString())->toBe('2026-11-23 10:00:05')
        // A refusal on the package's side is not the receiver's failure.
        ->and($endpoint->refresh()->consecutive_failures)->toBe(0)
        ->and($endpoint->failing_since)->toBeNull();
})->with([
    'private address' => [['url' => 'https://internal.example.com/hook'], true, 'ssrf_refused', 'Host resolves to a disallowed address.'],
    'no signing secret' => [[], false, 'signing', 'Webhook endpoint has no active primary signing secret.'],
    'refused header' => [['headers' => ['Host' => 'evil.example.com']], true, 'request_refused', 'Outbound request must not set Host or routing headers.'],
]);

it('refuses an attempt whose body has been pruned', function (): void {
    deliveryEndpoint();
    coordinator()->dispatch(invoicePaidMessage());
    onlyDelivery()->forceFill(['payload' => null])->save();

    coordinator()->work(50);

    expect(WebhookDeliveryAttempt::query()->sole()->error_code)->toBe('signing')
        ->and(WebhookDeliveryAttempt::query()->sole()->error_message)->toBe('Webhook delivery body has been pruned.');
});

it('posts with a 15 s timeout and allows an endpoint to lower it', function (?int $endpointTimeout, int $expectedTimeout): void {
    deliveryEndpoint(['timeout_seconds' => $endpointTimeout]);
    coordinator()->dispatch(invoicePaidMessage());

    coordinator()->work(50);

    expect($this->transfer->transportOptions[0]['timeout'])->toBe($expectedTimeout)
        ->and($this->transfer->transportOptions[0]['connect_timeout'])->toBe(min(3, $expectedTimeout));
})->with([
    'webhook default' => [null, 15],
    'shorter endpoint override' => [8, 8],
    'the shortest endpoint override' => [1, 1],
    'legacy override above both deployment limits' => [120, 15],
    'override within the HTTP ceiling but above the webhook timeout' => [45, 15],
]);

it('falls back to the webhook timeout when a stored endpoint timeout is below 1 second', function (int $storedTimeout): void {
    $endpoint = deliveryEndpoint();
    // Around the model, which refuses the value.
    DB::table('webhook_endpoints')->where('id', $endpoint->id)->update(['timeout_seconds' => $storedTimeout]);
    coordinator()->dispatch(invoicePaidMessage());

    coordinator()->work(50);

    expect($this->transfer->transportOptions[0]['timeout'])->toBe(15)
        ->and(onlyDelivery()->status)->toBe(WebhookDeliveryStatusEnum::Delivered);
})->with([
    'zero' => [0],
    'negative' => [
        // Only SQLite stores a negative value in every mode.
        fn (): int => DB::connection()->getDriverName() === 'sqlite' ? -5 : 0,
    ],
]);

it('applies the endpoint https override to the guard', function (): void {
    deliveryEndpoint(['url' => 'http://hooks.example.com/plain', 'https_only' => true]);
    coordinator()->dispatch(invoicePaidMessage());

    coordinator()->work(50);

    expect(WebhookDeliveryAttempt::query()->sole()->error_code)->toBe('ssrf_refused')
        ->and($this->transfer->requests)->toBe([]);
});

it('keeps each endpoint within its concurrency, counting deliveries other workers hold', function (): void {
    $single = deliveryEndpoint(['max_concurrency' => 1]);
    $default = deliveryEndpoint(['url' => 'https://other.example.com/receive']);

    foreach (['msg_1', 'msg_2', 'msg_3'] as $messageId) {
        coordinator()->dispatch(invoicePaidMessage($messageId));
    }

    $candidatesPerEndpoint = static function () use ($single, $default): array {
        $counts = array_count_values(array_column(app(DatabaseDeliveryStore::class)->dueCandidates(50, 2), 'endpointId'));

        return [$counts[$single->id] ?? 0, $counts[$default->id] ?? 0];
    };

    // One batch holds one candidate per free slot.
    expect($candidatesPerEndpoint())->toBe([1, 2]);

    WebhookDelivery::query()->where('endpoint_id', $single->id)->where('status', 'pending')->limit(1)->update(['claimed_until' => '2026-11-23 10:01:00']);

    // The run refills its batch, but never sends where another worker holds the slot.
    expect($candidatesPerEndpoint())->toBe([0, 2])
        ->and(coordinator()->work(50))->toBe(3)
        ->and(WebhookDelivery::query()->where('endpoint_id', $single->id)->where('status', 'pending')->count())->toBe(3)
        ->and(WebhookDelivery::query()->where('endpoint_id', $default->id)->where('status', 'delivered')->count())->toBe(3);
});

it('skips the oldest endpoint with zero concurrency so a limit of one still serves another endpoint', function (): void {
    $paused = deliveryEndpoint(['max_concurrency' => 0]);
    coordinator()->dispatch(invoicePaidMessage('msg_paused'));
    $paused->subscriptions()->delete();

    CarbonImmutable::setTestNow('2026-11-23 10:00:05');
    $healthy = deliveryEndpoint(['url' => 'https://other.example.com/receive']);
    coordinator()->dispatch(invoicePaidMessage('msg_healthy'));

    expect(coordinator()->work(limit: 1))->toBe(1)
        ->and($healthy->deliveries()->sole()->status)->toBe(WebhookDeliveryStatusEnum::Delivered)
        ->and($paused->deliveries()->sole()->attempts_count)->toBe(0)
        ->and(coordinator()->work(limit: 1))->toBe(0);

    $paused->forceFill(['max_concurrency' => 1])->save();

    expect(coordinator()->work(limit: 1))->toBe(1)
        ->and($paused->deliveries()->sole()->status)->toBe(WebhookDeliveryStatusEnum::Delivered);
});

it('uses only free concurrency so a leased endpoint cannot block another in a limited batch', function (int $concurrency, int $limit): void {
    $busy = deliveryEndpoint(['max_concurrency' => $concurrency]);

    foreach (['msg_leased', 'msg_busy_first', 'msg_busy_second'] as $messageId) {
        coordinator()->dispatch(invoicePaidMessage($messageId));
    }

    $store = app(DatabaseDeliveryStore::class);
    expect($store->claim($busy->deliveries()->where('event_id', 'msg_leased')->sole()->id, 60, 2))->not->toBeNull();
    $busy->subscriptions()->delete();

    CarbonImmutable::setTestNow('2026-11-23 10:00:05');
    $free = deliveryEndpoint(['url' => 'https://other.example.com/receive']);
    coordinator()->dispatch(invoicePaidMessage('msg_free'));

    expect(coordinator()->work($limit))->toBe($limit)
        ->and($free->deliveries()->sole()->status)->toBe(WebhookDeliveryStatusEnum::Delivered);
})->with([
    'saturated endpoint' => [1, 1],
    'one free slot' => [2, 2],
]);

it('takes a delivery back once a crashed worker\'s lease expires', function (): void {
    deliveryEndpoint();
    coordinator()->dispatch(invoicePaidMessage());
    onlyDelivery()->forceFill(['claimed_until' => '2026-11-23 10:01:30'])->save();

    expect(coordinator()->work(50))->toBe(0);

    CarbonImmutable::setTestNow('2026-11-23 10:01:30');

    expect(coordinator()->work(50))->toBe(1)
        ->and(onlyDelivery()->status)->toBe(WebhookDeliveryStatusEnum::Delivered);
});

it('holds a lease of the chain deadline plus a minute while it sends', function (): void {
    deliveryEndpoint();
    coordinator()->dispatch(invoicePaidMessage());
    $leaseSeenBySender = null;
    $this->transfer->respond(200);
    $recordLease = function () use (&$leaseSeenBySender): void {
        $leaseSeenBySender = WebhookDelivery::query()->sole()->claimed_until?->toDateTimeString();
    };
    $this->app->instance(PinnedHttpClient::class, PinnedHttpClient::forTesting(
        new HttpFactory,
        new RemoteUrlGuard($this->hostResolver),
        $this->app->make(OutboundHttpLimits::class),
        $this->clock,
        function ($request, array $options) use ($recordLease) {
            $recordLease();

            return ($this->transfer)($request, $options);
        },
    ));

    $this->app->forgetInstance(WebhookDeliveryCoordinator::class);
    coordinator()->work(50);

    expect($leaseSeenBySender)->toBe('2026-11-23 10:01:30');
});

it('claims at most the given number of due deliveries, oldest first', function (): void {
    deliveryEndpoint(['max_concurrency' => 10]);
    coordinator()->dispatch(invoicePaidMessage('msg_now'));
    coordinator()->dispatch(invoicePaidMessage('msg_late'));
    WebhookDelivery::query()->where('event_id', 'msg_late')->update(['next_attempt_at' => '2026-11-23 09:58:00']);

    expect(coordinator()->work(limit: 1))->toBe(1)
        ->and(WebhookDelivery::query()->where('event_id', 'msg_late')->sole()->status)->toBe(WebhookDeliveryStatusEnum::Delivered)
        ->and(WebhookDelivery::query()->where('event_id', 'msg_now')->sole()->status)->toBe(WebhookDeliveryStatusEnum::Pending);
});

it('skips deliveries of endpoints that are disabled or deleted, and settled deliveries', function (): void {
    $disabled = deliveryEndpoint();
    $deleted = deliveryEndpoint(['url' => 'https://other.example.com/receive']);
    coordinator()->dispatch(invoicePaidMessage());
    $disabled->forceFill(['is_active' => false])->save();
    $deleted->delete();

    expect(coordinator()->work(50))->toBe(0);

    $delivered = deliveryEndpoint();
    coordinator()->dispatch(invoicePaidMessage('msg_settled'));
    WebhookDelivery::query()->where('endpoint_id', $delivered->id)->update(['status' => 'delivered']);

    expect(coordinator()->work(50))->toBe(0)
        ->and($this->transfer->requests)->toBe([]);
});

it('works through due deliveries from the outbound:work-deliveries command', function (): void {
    deliveryEndpoint(['max_concurrency' => 5]);
    coordinator()->dispatch(invoicePaidMessage('msg_1'));
    coordinator()->dispatch(invoicePaidMessage('msg_2'));

    $this->artisan('outbound:work-deliveries', ['--limit' => 1])
        ->expectsOutput('Sent 1 webhook delivery attempt(s).')
        ->assertSuccessful();
    $this->artisan('outbound:work-deliveries')
        ->expectsOutput('Sent 1 webhook delivery attempt(s).')
        ->assertSuccessful();
});

it('refuses a limit below one', function (): void {
    $this->artisan('outbound:work-deliveries', ['--limit' => 0])
        ->expectsOutput('The --limit option must be a positive integer.')
        ->assertFailed();
});

it('cuts kept response header values at 255 characters and keeps none when there are none', function (): void {
    deliveryEndpoint(['max_concurrency' => 5]);
    $this->transfer->respond(200, ['Content-Type' => str_repeat('a', 300)])->respond(200);
    coordinator()->dispatch(invoicePaidMessage('msg_1'));
    coordinator()->dispatch(invoicePaidMessage('msg_2'));

    coordinator()->work(50);
    $attempts = WebhookDeliveryAttempt::query()->orderBy('id')->get();

    expect($attempts[0]->response_headers)->toBe(['content-type' => str_repeat('a', 255)])
        ->and($attempts[1]->response_headers)->toBe([])
        ->and($attempts[1]->receiver_request_id)->toBeNull()
        ->and($attempts[1]->response_bytes)->toBe(0)
        ->and($attempts[1]->retry_after_seconds)->toBeNull();
});

it('measures the attempt duration in whole milliseconds on a monotonic clock', function (): void {
    deliveryEndpoint();
    deliveryEndpoint(['url' => 'https://other.example.com/receive']);
    coordinator()->dispatch(invoicePaidMessage());
    // 87.999999 ms and exactly 88 ms: whole milliseconds, rounded down.
    $readings = [
        5_000_000_000, 5_000_000_000, 5_087_999_999, 5_087_999_999,
        6_000_000_000, 6_000_000_000, 6_088_000_000, 6_088_000_000,
    ];
    $coordinator = new WebhookDeliveryCoordinator(
        app(DatabaseDeliveryStore::class),
        app(WebhookSecretResolverContract::class),
        app(StandardWebhookSigner::class),
        app(PinnedHttpClient::class),
        app(RetryPolicy::class),
        app(OutboundHttpLimits::class),
        timeoutSeconds: 15,
        connectTimeoutSeconds: 3,
        defaultRetryPreset: WebhookRetryPresetEnum::Standard,
        defaultMaxConcurrency: 2,
        maxResponseBytes: 1_048_576,
        exceptionHandler: app(ExceptionHandler::class),
        disablePolicy: app(EndpointDisablePolicy::class),
        events: app(Dispatcher::class),
        userPublicIdResolver: app(UserPublicIdResolverContract::class),
        nanosecondClock: function () use (&$readings): int {
            return (int) array_shift($readings);
        },
    );

    $coordinator->work(50);

    expect(WebhookDeliveryAttempt::query()->orderBy('id')->pluck('duration_ms')->all())->toBe([87, 88]);
});

it('drops its result when another worker recorded this attempt after the lease ran out', function (): void {
    deliveryEndpoint();
    coordinator()->dispatch(invoicePaidMessage());
    $this->app->instance(PinnedHttpClient::class, PinnedHttpClient::forTesting(
        new HttpFactory,
        new RemoteUrlGuard($this->hostResolver),
        $this->app->make(OutboundHttpLimits::class),
        $this->clock,
        function ($request, array $options) {
            // Another worker took the expired lease and recorded attempt 1 first.
            WebhookDelivery::query()->update(['attempts_count' => 1]);

            return ($this->transfer)($request, $options);
        },
    ));
    $this->app->forgetInstance(WebhookDeliveryCoordinator::class);

    expect(coordinator()->work(50))->toBe(1)
        ->and(WebhookDeliveryAttempt::query()->count())->toBe(0)
        ->and(onlyDelivery()->status)->toBe(WebhookDeliveryStatusEnum::Pending)
        ->and(onlyDelivery()->claimed_until)->not->toBeNull()
        ->and(WebhookEndpoint::query()->sole()->last_success_at)->toBeNull();
});

it('keeps the replacement lease and its successful result when an older lease reports failure first', function (): void {
    deliveryEndpoint();
    coordinator()->dispatch(invoicePaidMessage());
    $store = app(DatabaseDeliveryStore::class);
    $pending = onlyDelivery();
    $deliveryId = $pending->id;
    expect($store->isSendable($pending))->toBeFalse()
        ->and($store->hasOwnedExpiredClaim($pending))->toBeFalse();

    $expiredClaim = $store->claim($deliveryId, 1, 2);
    expect($expiredClaim)->not->toBeNull()
        ->and($store->isSendable($expiredClaim))->toBeTrue()
        ->and($store->hasOwnedExpiredClaim($expiredClaim))->toBeFalse();

    CarbonImmutable::setTestNow('2026-11-23 10:00:01');
    expect($store->isSendable($expiredClaim))->toBeFalse()
        ->and($store->hasOwnedExpiredClaim($expiredClaim))->toBeTrue();
    $replacementClaim = $store->claim($deliveryId, 60, 2);
    expect($replacementClaim)->not->toBeNull()
        ->and($store->isSendable($expiredClaim))->toBeFalse()
        ->and($store->hasOwnedExpiredClaim($expiredClaim))->toBeFalse()
        ->and($store->isSendable($replacementClaim))->toBeTrue();

    $attemptedAt = CarbonImmutable::now('UTC');
    $attempt = [
        'attempt' => 1,
        'webhook_timestamp' => $attemptedAt->getTimestamp(),
        'signature_schemes' => 'v1',
        'attempted_at' => $attemptedAt,
    ];
    $recordedOldFailure = $store->recordAttempt(
        $expiredClaim,
        [...$attempt, 'status' => WebhookAttemptStatusEnum::Failed, 'http_status' => 500],
        ['status' => WebhookDeliveryStatusEnum::Pending, 'next_attempt_at' => $attemptedAt->addSecond()],
        false,
        true,
    );
    // The replacement already sent its request. Body expiry only prevents
    // preparation refusals from counting and must preserve a receiver result.
    onlyDelivery()->forceFill(['payload_expires_at' => $attemptedAt])->save();
    $recordedCurrentSuccess = $store->recordAttempt(
        $replacementClaim,
        [...$attempt, 'status' => WebhookAttemptStatusEnum::Delivered, 'http_status' => 200],
        ['status' => WebhookDeliveryStatusEnum::Delivered, 'next_attempt_at' => null, 'delivered_at' => $attemptedAt],
        true,
        true,
    );
    CarbonImmutable::setTestNow('2026-11-23 10:00:02');

    expect($recordedOldFailure)->toBeFalse()
        ->and($recordedCurrentSuccess)->toBeTrue()
        ->and(onlyDelivery()->status)->toBe(WebhookDeliveryStatusEnum::Delivered)
        ->and(WebhookDeliveryAttempt::query()->sole()->http_status)->toBe(200)
        ->and(coordinator()->work(1))->toBe(0);
});

it('drops a preparation refusal if its delivery stops being eligible before recording', function (array $changes): void {
    deliveryEndpoint();
    coordinator()->dispatch(invoicePaidMessage());
    $store = app(DatabaseDeliveryStore::class);
    $claim = $store->claim(onlyDelivery()->id, 1, 2);
    expect($claim)->not->toBeNull();
    CarbonImmutable::setTestNow('2026-11-23 10:00:01');
    expect($store->hasOwnedExpiredClaim($claim))->toBeTrue();

    onlyDelivery()->forceFill($changes)->save();
    $attemptedAt = CarbonImmutable::now('UTC');

    expect($store->hasOwnedExpiredClaim($claim))->toBeFalse()
        ->and($store->recordAttempt(
            $claim,
            [
                'attempt' => 1,
                'webhook_timestamp' => $attemptedAt->getTimestamp(),
                'signature_schemes' => 'v1',
                'attempted_at' => $attemptedAt,
                'status' => WebhookAttemptStatusEnum::Refused,
                'error_code' => 'dns',
            ],
            ['status' => WebhookDeliveryStatusEnum::Pending, 'next_attempt_at' => $attemptedAt->addSecond()],
            false,
            false,
            shouldRequireLiveDelivery: true,
        ))->toBeFalse()
        ->and(WebhookDeliveryAttempt::query()->count())->toBe(0);
})->with([
    'payload expires at this second' => [['payload_expires_at' => '2026-11-23 10:00:01']],
    'payload was cleared' => [['payload' => null]],
    'delivery was settled' => [['status' => WebhookDeliveryStatusEnum::Delivered]],
]);

it('honours the receiver Retry-After floor on a rate-limited delivery', function (): void {
    deliveryEndpoint();
    $this->transfer->respond(429, ['Retry-After' => '120']);
    coordinator()->dispatch(invoicePaidMessage());

    coordinator()->work(50);

    expect(onlyDelivery()->next_attempt_at?->toDateTimeString())->toBe('2026-11-23 10:02:00');
});

it('treats an empty scope column setting as instance scope', function (): void {
    config()->set('outbound.webhooks.scope_column', '');
    $this->app->forgetInstance(DatabaseDeliveryStore::class);
    $this->app->forgetInstance(WebhookDeliveryCoordinator::class);
    deliveryEndpoint();

    expect(fn () => coordinator()->dispatch(invoicePaidMessage(), 'p1'))
        ->toThrow(InvalidArgumentException::class, 'A webhook scope needs outbound.webhooks.scope_column.')
        ->and(coordinator())->toBe(coordinator());
});

it('refuses a work limit below one', function (): void {
    coordinator()->work(0);
})->throws(InvalidArgumentException::class, 'The work limit must be at least 1.');

it('claims nothing for an endpoint already over its concurrency', function (): void {
    $endpoint = deliveryEndpoint(['max_concurrency' => 1]);

    foreach (['msg_1', 'msg_2', 'msg_3'] as $messageId) {
        coordinator()->dispatch(invoicePaidMessage($messageId));
    }
    WebhookDelivery::query()->whereIn('event_id', ['msg_1', 'msg_2'])->update(['claimed_until' => '2026-11-23 10:01:00']);

    expect(coordinator()->work(50))->toBe(0)
        ->and($this->transfer->requests)->toBe([]);
});

it('records nothing for a delivery deleted while it was being sent', function (): void {
    $endpoint = deliveryEndpoint();
    coordinator()->dispatch(invoicePaidMessage());
    $this->app->instance(PinnedHttpClient::class, PinnedHttpClient::forTesting(
        new HttpFactory,
        new RemoteUrlGuard($this->hostResolver),
        $this->app->make(OutboundHttpLimits::class),
        $this->clock,
        function ($request, array $options) {
            WebhookDelivery::query()->delete();

            return ($this->transfer)($request, $options);
        },
    ));
    $this->app->forgetInstance(WebhookDeliveryCoordinator::class);

    expect(coordinator()->work(50))->toBe(1)
        ->and(WebhookDeliveryAttempt::query()->count())->toBe(0)
        ->and($endpoint->refresh()->last_success_at)->toBeNull();
});

it('keeps a delivery cancelled while it was being sent cancelled, with no attempt recorded', function (): void {
    Event::fake([WebhookDeliveredEvent::class]);
    deliveryEndpoint();
    coordinator()->dispatch(invoicePaidMessage());
    $this->app->instance(PinnedHttpClient::class, PinnedHttpClient::forTesting(
        new HttpFactory,
        new RemoteUrlGuard($this->hostResolver),
        $this->app->make(OutboundHttpLimits::class),
        $this->clock,
        function ($request, array $options) {
            // The eraser cancels the person's pending delivery after the claim.
            WebhookDelivery::query()->update(['status' => WebhookDeliveryStatusEnum::Cancelled->value, 'payload' => null]);

            return ($this->transfer)($request, $options);
        },
    ));
    $this->app->forgetInstance(WebhookDeliveryCoordinator::class);

    coordinator()->work(50);

    expect(onlyDelivery()->status)->toBe(WebhookDeliveryStatusEnum::Cancelled)
        ->and(onlyDelivery()->delivered_at)->toBeNull()
        ->and(WebhookDeliveryAttempt::query()->count())->toBe(0);
    Event::assertNotDispatched(WebhookDeliveredEvent::class);
});

it('never sends a claimed delivery that is cancelled before its transport starts', function (): void {
    deliveryEndpoint();
    coordinator()->dispatch(invoicePaidMessage());
    // The eraser commits its cancel between this worker's claim and its send.
    Event::listen(WebhookSignedEvent::class, function (): void {
        WebhookDelivery::query()->update(['status' => WebhookDeliveryStatusEnum::Cancelled->value, 'payload' => null]);
    });

    coordinator()->work(50);

    expect($this->transfer->requests)->toBe([])
        ->and(onlyDelivery()->status)->toBe(WebhookDeliveryStatusEnum::Cancelled)
        ->and(WebhookDeliveryAttempt::query()->count())->toBe(0);
});

it('skips a delivery cancelled during resolution and continues serving its endpoint', function (): void {
    deliveryEndpoint();
    $cancelled = coordinator()->dispatch(invoicePaidMessage('msg_cancelled'))->sole();
    $live = coordinator()->dispatch(invoicePaidMessage('msg_live'))->sole();
    $this->mock(ExceptionHandler::class)->shouldReceive('report')->never();
    $resolver = new class implements HostResolverContract
    {
        public function resolve(string $host): array
        {
            // The eraser commits its cancel while DNS answers.
            WebhookDelivery::query()->where('event_id', 'msg_cancelled')->update(['status' => WebhookDeliveryStatusEnum::Cancelled->value, 'payload' => null]);

            return ['93.184.216.34'];
        }
    };
    $this->app->instance(PinnedHttpClient::class, PinnedHttpClient::forTesting(
        new HttpFactory,
        new RemoteUrlGuard($resolver),
        $this->app->make(OutboundHttpLimits::class),
        $this->clock,
        $this->transfer,
    ));
    $this->app->forgetInstance(WebhookDeliveryCoordinator::class);

    coordinator()->work(50);

    expect($this->transfer->requests)->toHaveCount(1)
        ->and($cancelled->refresh()->status)->toBe(WebhookDeliveryStatusEnum::Cancelled)
        ->and($cancelled->attempts()->count())->toBe(0)
        ->and($live->refresh()->status)->toBe(WebhookDeliveryStatusEnum::Delivered);
});

it('never claims or sends a delivery whose body has expired, before prune runs', function (): void {
    deliveryEndpoint();
    coordinator()->dispatch(invoicePaidMessage());
    onlyDelivery()->forceFill(['payload_expires_at' => CarbonImmutable::now()->subSecond()])->save();

    expect(coordinator()->work(50))->toBe(0)
        ->and($this->transfer->requests)->toBe([])
        ->and(onlyDelivery()->claimed_until)->toBeNull();
});

it('never sends a body that expires between the claim and the transport', function (): void {
    deliveryEndpoint();
    coordinator()->dispatch(invoicePaidMessage());
    Event::listen(WebhookSignedEvent::class, function (): void {
        WebhookDelivery::query()->update(['payload_expires_at' => CarbonImmutable::now()->subSecond()]);
    });

    coordinator()->work(50);

    expect($this->transfer->requests)->toBe([]);
});

it('records the asker the claim stored, and clears it from the delivery once recorded', function (): void {
    deliveryEndpoint();
    coordinator()->dispatch(invoicePaidMessage());
    $askerId = (int) DB::table('users')->insertGetId(['name' => 'Asker', 'email' => 'asker@example.com', 'password' => 'x']);
    onlyDelivery()->forceFill(['next_attempt_trigger' => 'manual', 'next_attempt_triggered_by' => $askerId])->save();

    coordinator()->work(50);

    expect(WebhookDeliveryAttempt::query()->sole()->triggered_by)->toBe($askerId)
        ->and(onlyDelivery()->claimed_triggered_by)->toBeNull();
});

it('does not attribute an attempt to an asker erased while it was being sent', function (): void {
    deliveryEndpoint();
    coordinator()->dispatch(invoicePaidMessage(), subjectPublicId: '0198c0b6-3c3e-7d3f-9a3e-2f1f3b9b6a11');
    $askerId = (int) DB::table('users')->insertGetId(['name' => 'Asker', 'email' => 'asker@example.com', 'password' => 'x']);
    onlyDelivery()->forceFill(['next_attempt_trigger' => 'manual', 'next_attempt_triggered_by' => $askerId])->save();
    $this->app->instance(PinnedHttpClient::class, PinnedHttpClient::forTesting(
        new HttpFactory,
        new RemoteUrlGuard($this->hostResolver),
        $this->app->make(OutboundHttpLimits::class),
        $this->clock,
        function ($request, array $options) use ($askerId) {
            // The asker is erased; the delivery is someone else's, so it goes on.
            app(OutboundEraser::class)->erase((string) $askerId, (string) Str::uuid(), OutboundEraser::DELETE);

            return ($this->transfer)($request, $options);
        },
    ));
    $this->app->forgetInstance(WebhookDeliveryCoordinator::class);

    coordinator()->work(50);

    expect(WebhookDeliveryAttempt::query()->sole())
        ->triggered_by->toBeNull()
        ->trigger->toBe(WebhookAttemptTriggerEnum::Manual)
        ->and(onlyDelivery()->status)->toBe(WebhookDeliveryStatusEnum::Delivered);
});

it('never writes back an asker the eraser unlinked, even when a new redelivery is asked while it is sent', function (): void {
    deliveryEndpoint();
    coordinator()->dispatch(invoicePaidMessage());
    $firstAskerId = (int) DB::table('users')->insertGetId(['name' => 'First', 'email' => 'first@example.com', 'password' => 'x']);
    $secondAskerId = (int) DB::table('users')->insertGetId(['name' => 'Second', 'email' => 'second@example.com', 'password' => 'x']);
    onlyDelivery()->forceFill(['next_attempt_trigger' => 'manual', 'next_attempt_triggered_by' => $firstAskerId])->save();
    $this->app->instance(PinnedHttpClient::class, PinnedHttpClient::forTesting(
        new HttpFactory,
        new RemoteUrlGuard($this->hostResolver),
        $this->app->make(OutboundHttpLimits::class),
        $this->clock,
        function ($request, array $options) use ($firstAskerId, $secondAskerId) {
            // The first asker is erased, then a second one asks again.
            app(OutboundEraser::class)->erase((string) $firstAskerId, (string) Str::uuid(), OutboundEraser::DELETE);
            coordinator()->redeliver(onlyDelivery(), $secondAskerId);

            return ($this->transfer)($request, $options);
        },
    ));
    $this->app->forgetInstance(WebhookDeliveryCoordinator::class);

    coordinator()->work(50);

    expect(WebhookDeliveryAttempt::query()->sole()->triggered_by)->toBeNull()
        ->and(onlyDelivery()->next_attempt_triggered_by)->toBe($secondAskerId);

});

it('stores the subject public id the product names at dispatch, and only a UUID', function (): void {
    deliveryEndpoint();
    $subjectPublicId = '0198c0b6-3c3e-7d3f-9a3e-2f1f3b9b6a11';

    coordinator()->dispatch(invoicePaidMessage(), subjectPublicId: strtoupper($subjectPublicId));

    // Stored in lower case, the spelling the eraser compares.
    expect(onlyDelivery()->subject_public_id)->toBe($subjectPublicId)
        ->and(onlyDelivery()->toArray())->not->toHaveKey('subject_public_id')
        ->and(fn () => coordinator()->dispatch(invoicePaidMessage('msg_other'), subjectPublicId: 'user-42'))
        ->toThrow(InvalidArgumentException::class, 'The subject public id must be a UUID.');
});

it('stores no subject public id when the product names none', function (): void {
    deliveryEndpoint();

    coordinator()->dispatch(invoicePaidMessage());

    expect(onlyDelivery()->subject_public_id)->toBeNull();
});

it('sends to a plain-http URL when neither the endpoint nor the config asks for https', function (): void {
    deliveryEndpoint(['url' => 'http://hooks.example.com/plain']);
    coordinator()->dispatch(invoicePaidMessage());

    coordinator()->work(50);

    expect((string) $this->transfer->requests[0]->getUri())->toBe('http://hooks.example.com/plain')
        ->and(onlyDelivery()->status)->toBe(WebhookDeliveryStatusEnum::Delivered);
});

/*
 * Review of #25 (2026-11-23): receiver-controlled text, overlapping workers,
 * fairness between endpoints, and the per-endpoint private-host switch.
 */

it('stores a receiver\'s request id and header values as valid, bounded text', function (string $requestId, ?string $expectedRequestId): void {
    deliveryEndpoint();
    $this->transfer->respond(500, ['X-Request-Id' => $requestId, 'Content-Type' => str_repeat('é', 254)."\xff\u{202E}é", 'Date' => "Mon\u{202E}day\xff"]);
    coordinator()->dispatch(invoicePaidMessage());

    coordinator()->work(50);
    $attempt = WebhookDeliveryAttempt::query()->sole();
    $contentType = (string) ($attempt->response_headers['content-type'] ?? '');

    expect($attempt->receiver_request_id)->toBe($expectedRequestId)
        ->and(mb_check_encoding($contentType, 'UTF-8'))->toBeTrue()
        ->and(mb_strlen($contentType))->toBe(255)
        ->and($contentType)->toBe(str_repeat('é', 254).'?')
        ->and($attempt->response_headers['date'] ?? null)->toBe('Monday?')
        ->and(onlyDelivery()->attempts_count)->toBe(1);
})->with([
    'cut inside a two-byte character' => [str_repeat('a', 63).'é', str_repeat('a', 63)],
    'keeps a full 128-character id' => [str_repeat('a', 128), str_repeat('a', 128)],
    'omits an overlong id instead of truncating it' => [str_repeat('a', 129), null],
    'invalid bytes' => ["req-\xff\xfe-1", 'req--1'],
    'markup' => ['<script>alert(1)</script>', 'scriptalert1script'],
    'nothing usable' => ['é', null],
]);

it('keeps a 2xx delivered when the full attempt row cannot be stored', function (): void {
    deliveryEndpoint();
    $this->transfer->respond(204, ['X-Request-Id' => 'req-1']);
    coordinator()->dispatch(invoicePaidMessage());
    WebhookDeliveryAttempt::creating(function (WebhookDeliveryAttempt $attempt): void {
        if ($attempt->receiver_request_id !== null) {
            throw new RuntimeException('Incorrect string value for column receiver_request_id');
        }
    });

    expect(coordinator()->work(50))->toBe(1)
        ->and(onlyDelivery()->status)->toBe(WebhookDeliveryStatusEnum::Delivered)
        ->and(onlyDelivery()->attempts_count)->toBe(1)
        ->and(WebhookDeliveryAttempt::query()->sole()->status)->toBe(WebhookAttemptStatusEnum::Delivered)
        ->and(WebhookDeliveryAttempt::query()->sole()->http_status)->toBe(204)
        ->and(WebhookDeliveryAttempt::query()->sole()->response_headers)->toBeNull();
});

it('records an unexpected error as a refused attempt and carries on with the batch', function (): void {
    $broken = deliveryEndpoint(['headers' => ['X-List' => ['a', 'b']]]);
    $healthy = deliveryEndpoint(['url' => 'https://other.example.com/receive']);
    coordinator()->dispatch(invoicePaidMessage());

    expect(coordinator()->work(50))->toBe(2);

    $brokenDelivery = WebhookDelivery::query()->where('endpoint_id', $broken->id)->sole();
    $brokenAttempt = $brokenDelivery->attempts()->sole();

    expect($brokenAttempt->status)->toBe(WebhookAttemptStatusEnum::Refused)
        ->and($brokenAttempt->error_code)->toBe('internal_error')
        ->and($brokenAttempt->error_message)->toBe('The attempt could not be prepared.')
        ->and($brokenDelivery->attempts_count)->toBe(1)
        ->and($brokenDelivery->next_attempt_at?->toDateTimeString())->toBe('2026-11-23 10:00:05')
        ->and(WebhookDelivery::query()->where('endpoint_id', $healthy->id)->sole()->status)->toBe(WebhookDeliveryStatusEnum::Delivered);
});

it('refuses and reports a delivery whose stored body no longer decrypts, and sends nothing', function (): void {
    // Mocked before the coordinator singleton is first resolved.
    $reported = [];
    $this->mock(ExceptionHandler::class)->shouldReceive('report')->andReturnUsing(function (Throwable $exception) use (&$reported): void {
        $reported[] = $exception;
    });
    deliveryEndpoint();
    coordinator()->dispatch(invoicePaidMessage());
    // A corrupt body that still carries the current envelope prefix.
    $stored = (string) DB::table('webhook_deliveries')->value('payload');
    DB::table('webhook_deliveries')->update(['payload' => substr($stored, 0, -8).'AAAAAAA=']);

    expect(coordinator()->work(50))->toBe(1)
        ->and($this->transfer->requests)->toBe([])
        ->and(onlyDelivery()->attempts()->sole()->status)->toBe(WebhookAttemptStatusEnum::Refused)
        ->and($reported)->toHaveCount(1)
        ->and($reported[0])->toBeInstanceOf(DecryptException::class);
});

it('never sends a queued delivery that uses a legacy value once the conversion is recorded', function (string $table, string $column, bool $isSwitchOn): void {
    config()->set('outbound.encryption.should_accept_legacy', $isSwitchOn);
    $endpoint = deliveryEndpoint(['headers' => ['X-Fixture' => 'a']]);
    [$delivery] = coordinator()->dispatch(invoicePaidMessage())->all();
    $plaintext = match ($column) {
        'headers' => '{"X-Fixture":"a"}',
        'secret' => $endpoint->secrets()->sole()->secret,
        'payload' => $delivery->payload,
    };
    // The value itself is right: only its format and the record can refuse it.
    DB::table($table)->update([$column => Crypt::encryptString($plaintext)]);

    expect(coordinator()->work(50))->toBe(1)
        ->and($this->transfer->requests)->toBe([])
        ->and($delivery->attempts()->sole()->status)->toBe(WebhookAttemptStatusEnum::Refused);

    // While the conversion is open, the switch alone decides.
    reopenLegacyConversion();
    $this->travel(1)->hours();
    CarbonImmutable::setTestNow(CarbonImmutable::now());
    expect(coordinator()->work(50))->toBe(1)
        ->and($this->transfer->requests)->toHaveCount($isSwitchOn ? 1 : 0);
})->with([
    'body' => ['webhook_deliveries', 'payload'],
    'headers' => ['webhook_endpoints', 'headers'],
    'signing secret' => ['webhook_endpoint_secrets', 'secret'],
])->with(['switch on' => true, 'switch off' => false]);

it('retires every legacy value, and nothing else, with the code of the upgrade guide', function (): void {
    $healthyEndpoint = deliveryEndpoint(['headers' => ['X-Fixture' => 'healthy']]);
    [$healthyDelivery] = coordinator()->dispatch(invoicePaidMessage('msg_healthy'))->all();
    $endpoint = deliveryEndpoint(['url' => 'https://other.example.com/receive', 'headers' => ['X-Fixture' => 'a']], eventTypes: ['other']);
    $deletedEndpoint = deliveryEndpoint(['headers' => ['X-Fixture' => 'a']], eventTypes: ['other']);
    $deletedEndpoint->delete();
    $legacyDelivery = $healthyDelivery->replicate()->forceFill(['public_id' => (string) Str::uuid(), 'event_id' => 'msg_legacy']);
    $legacyDelivery->save();
    $legacySecrets = DB::table('webhook_endpoint_secrets')->whereIn('endpoint_id', [$endpoint->id, $deletedEndpoint->id])->orderBy('id')->pluck('id')->all();
    // Ids of one table that name healthy rows of another: a mixed-up list would delete these.
    DB::table('webhook_deliveries')->where('id', $legacyDelivery->id)->update(['id' => 1_000_000]);
    DB::table('webhook_deliveries')->where('id', $healthyDelivery->id)->update(['id' => $legacySecrets[0]]);

    DB::table('webhook_endpoint_secrets')->whereIn('id', $legacySecrets)->update(['secret' => Crypt::encryptString('stored later')]);
    DB::table('webhook_endpoints')->whereIn('id', [$endpoint->id, $deletedEndpoint->id])->update(['headers' => Crypt::encryptString('stored later')]);
    DB::table('webhook_deliveries')->where('id', 1_000_000)->update(['payload' => Crypt::encryptString('stored later')]);
    $healthyRows = fn (): array => [
        DB::table('webhook_endpoints')->find($healthyEndpoint->id),
        DB::table('webhook_endpoint_secrets')->where('endpoint_id', $healthyEndpoint->id)->get()->all(),
        DB::table('webhook_deliveries')->where('event_id', 'msg_healthy')->get()->all(),
    ];
    $healthyBefore = $healthyRows();
    $this->artisan('outbound:check')->assertFailed()->run();

    $guide = (string) file_get_contents(__DIR__.'/../../../../UPGRADING.md');
    $section = Str::before(Str::after($guide, "### Retire legacy values\n"), "\n### ");
    preg_match_all('/^```php\n(.*?)^```$/ms', $section, $codeBlocks);
    expect($codeBlocks[1])->toHaveCount(3);

    foreach ($codeBlocks[1] as $code) {
        $scriptPath = (string) tempnam(sys_get_temp_dir(), 'outbound-guide-');

        try {
            file_put_contents($scriptPath, "<?php\n".$code);
            // A scope of its own, as each block is run on its own.
            (static function () use ($scriptPath): void {
                require $scriptPath;
            })();
        } finally {
            unlink($scriptPath);
        }
    }

    $this->artisan('outbound:check')->assertSuccessful()->run();
    expect($healthyRows())->toEqual($healthyBefore)
        ->and(WebhookDelivery::query()->pluck('event_id')->all())->toBe(['msg_healthy'])
        ->and(DB::table('webhook_endpoint_secrets')->whereIn('id', $legacySecrets)->exists())->toBeFalse()
        ->and($endpoint->secrets()->sole()->is_primary)->toBeTrue()
        ->and($deletedEndpoint->secrets()->exists())->toBeFalse()
        ->and(DB::table('webhook_encryption_conversions')->count())->toBe(1);
});

it('never sends a value that was encrypted for another place', function (string $source, bool $isLegacyAccepted): void {
    reopenLegacyConversion();
    config()->set('outbound.encryption.should_accept_legacy', $isLegacyAccepted);
    $otherEndpoint = deliveryEndpoint(['url' => 'https://other.example.com/receive', 'headers' => ['Authorization' => 'Bearer OTHER']], eventTypes: ['other']);
    deliveryEndpoint();
    coordinator()->dispatch(invoicePaidMessage());
    $movedValue = match ($source) {
        'signing secret of another endpoint' => DB::table('webhook_endpoint_secrets')->where('endpoint_id', $otherEndpoint->id)->value('secret'),
        'headers of another endpoint' => DB::table('webhook_endpoints')->where('id', $otherEndpoint->id)->value('headers'),
        'value of the application' => Crypt::encryptString('application secret'),
    };
    expect($movedValue)->toBeString();
    DB::table('webhook_deliveries')->update(['payload' => $movedValue]);

    expect(coordinator()->work(50))->toBe(1)
        ->and($this->transfer->requests)->toBe([])
        ->and(onlyDelivery()->attempts()->sole()->status)->toBe(WebhookAttemptStatusEnum::Refused);
})->with(['signing secret of another endpoint', 'headers of another endpoint', 'value of the application'])->with(['legacy refused' => false, 'legacy accepted' => true]);

it('never sends the headers or the body of another row', function (): void {
    $otherEndpoint = deliveryEndpoint(['headers' => ['Authorization' => 'Bearer OTHER']], eventTypes: ['other']);
    $endpoint = deliveryEndpoint();
    [$delivery] = coordinator()->dispatch(invoicePaidMessage('msg_1'))->all();
    DB::table('webhook_endpoints')->where('id', $endpoint->id)->update(['headers' => DB::table('webhook_endpoints')->where('id', $otherEndpoint->id)->value('headers')]);

    expect(coordinator()->work(50))->toBe(1)
        ->and($this->transfer->requests)->toBe([])
        ->and($delivery->attempts()->sole()->error_code)->toBe('internal_error');

    DB::table('webhook_endpoints')->where('id', $endpoint->id)->update(['headers' => null]);
    [$otherDelivery] = coordinator()->dispatch(invoicePaidMessage('msg_2'))->all();
    // The digest is moved along with the body, so only the row binding can refuse it.
    DB::table('webhook_deliveries')->where('id', $otherDelivery->id)
        ->update((array) DB::table('webhook_deliveries')->where('id', $delivery->id)->first(['payload', 'payload_hash']));

    expect(coordinator()->work(50))->toBe(1)
        ->and($this->transfer->requests)->toBe([])
        ->and($otherDelivery->attempts()->sole()->error_code)->toBe('internal_error');
});

it('neither signs with a secret nor sends a delivery that was handed to another endpoint', function (string $table): void {
    deliveryEndpoint();
    coordinator()->dispatch(invoicePaidMessage());
    // Subscribed to nothing and without a secret, so the moved secret is its only one.
    $otherEndpoint = deliveryEndpoint(['url' => 'https://other.example.com/receive'], eventTypes: ['other'], hasSecret: $table === 'webhook_deliveries');

    if ($table === 'webhook_endpoint_secrets') {
        WebhookDelivery::query()->delete();
        coordinator()->dispatch(new WebhookMessage('msg_other', 'other', new DateTimeImmutable, ['a' => 1]));
    }

    DB::table($table)->update(['endpoint_id' => $otherEndpoint->id]);

    expect(coordinator()->work(50))->toBe(1)
        ->and($this->transfer->requests)->toBe([]);
    $attempt = onlyDelivery()->attempts()->sole();
    expect($attempt->status)->toBe(WebhookAttemptStatusEnum::Refused)
        ->and($attempt->error_code)->toBe('internal_error');
})->with(['webhook_endpoint_secrets', 'webhook_deliveries']);

it('refuses a body without its own digest', function (?string $storedDigest): void {
    deliveryEndpoint();
    coordinator()->dispatch(invoicePaidMessage());
    DB::table('webhook_deliveries')->update(['payload_hash' => $storedDigest]);

    expect(coordinator()->work(50))->toBe(1)
        ->and($this->transfer->requests)->toBe([]);
    $attempt = onlyDelivery()->attempts()->sole();
    expect($attempt->status)->toBe(WebhookAttemptStatusEnum::Refused)
        ->and($attempt->error_code)->toBe('signing')
        ->and($attempt->error_message)->toBe('Webhook delivery body does not match its stored digest.');
})->with(['missing' => null, 'another body' => 'sha256:'.hash('sha256', 'another body')]);

it('never sends a delivery twice when a second worker starts while the first is still sending', function (): void {
    $endpointNames = ['a', 'b', 'c', 'd', 'e', 'f', 'g', 'h'];
    $resolverAnswers = [];

    foreach ($endpointNames as $endpointName) {
        $resolverAnswers["{$endpointName}.example.com"] = ['93.184.216.34'];
    }
    $sentHosts = [];
    $secondWorkerHasRun = false;
    $this->app->instance(PinnedHttpClient::class, PinnedHttpClient::forTesting(
        new HttpFactory,
        new RemoteUrlGuard(new FakeHostResolver(answers: $resolverAnswers)),
        $this->app->make(OutboundHttpLimits::class),
        $this->clock,
        function ($request, array $options) use (&$sentHosts, &$secondWorkerHasRun) {
            $sentHosts[] = explode('.', $request->getUri()->getHost())[0];
            // Every send takes the full 15 s webhook timeout.
            CarbonImmutable::setTestNow(CarbonImmutable::now()->addSeconds(15));

            if (count($sentHosts) === 7 && ! $secondWorkerHasRun) {
                $secondWorkerHasRun = true;
                app(WebhookDeliveryCoordinator::class)->work(50);
            }

            return ($this->transfer)($request, $options);
        },
    ));
    $this->app->forgetInstance(WebhookDeliveryCoordinator::class);

    foreach ($endpointNames as $endpointName) {
        deliveryEndpoint(['url' => "https://{$endpointName}.example.com/receive"]);
    }
    coordinator()->dispatch(invoicePaidMessage());

    coordinator()->work(50);

    expect($sentHosts)->toEqualCanonicalizing($endpointNames)
        ->and(WebhookDelivery::query()->where('status', 'delivered')->count())->toBe(8)
        ->and(WebhookDeliveryAttempt::query()->count())->toBe(8);
});

it('gives every endpoint its turn when another has a large backlog', function (): void {
    $busy = deliveryEndpoint();
    $quiet = deliveryEndpoint(['url' => 'https://other.example.com/receive'], ['invoice.voided']);

    foreach (range(1, 60) as $messageNumber) {
        coordinator()->dispatch(invoicePaidMessage("msg_{$messageNumber}"));
    }
    WebhookDelivery::query()->update(['next_attempt_at' => '2026-11-23 09:00:00']);
    coordinator()->dispatch(new WebhookMessage('msg_quiet', 'invoice.voided', new DateTimeImmutable('2026-11-23 09:59:00'), []));

    // The first batch holds the busy endpoint's two slots and the quiet one.
    expect(coordinator()->work(3))->toBe(3)
        ->and(WebhookDelivery::query()->where('endpoint_id', $quiet->id)->sole()->status)->toBe(WebhookDeliveryStatusEnum::Delivered)
        ->and(WebhookDelivery::query()->where('endpoint_id', $busy->id)->where('status', 'delivered')->count())->toBe(2);
});

it('gives another organisation a turn within the shared time budget', function (?int $maxSeconds, int $deliveryBoundNanoseconds, int $expectedAttempts): void {
    $firstOrganisation = (string) Str::uuid();
    $secondOrganisation = (string) Str::uuid();

    $firstEndpoint = deliveryEndpoint(['organisation_id' => $firstOrganisation]);
    $firstEndpoint->subscriptions()->create(['event_type' => 'invoice.voided']);

    foreach (range(2, 5) as $endpointNumber) {
        deliveryEndpoint(['organisation_id' => $firstOrganisation, 'url' => "https://hooks.example.com/receiver-{$endpointNumber}"]);
    }

    deliveryEndpoint(['organisation_id' => $secondOrganisation, 'url' => 'https://other.example.com/receive']);
    coordinator()->dispatch(invoicePaidMessage('msg_old'), organisationId: $firstOrganisation);
    [$deferredDelivery] = coordinator()->dispatch(new WebhookMessage('msg_deferred', 'invoice.voided', new DateTimeImmutable, []), organisationId: $firstOrganisation)->all();
    WebhookDelivery::query()->update(['next_attempt_at' => '2026-11-23 09:00:00']);
    [$healthyDelivery] = coordinator()->dispatch(invoicePaidMessage('msg_new'), organisationId: $secondOrganisation)->all();

    $elapsedNanoseconds = 0;
    $healthyStartedAt = null;
    $this->app->instance(PinnedHttpClient::class, PinnedHttpClient::forTesting(
        new HttpFactory,
        new RemoteUrlGuard($this->hostResolver),
        $this->app->make(OutboundHttpLimits::class),
        $this->clock,
        function ($request, array $options) use (&$elapsedNanoseconds, &$healthyStartedAt) {
            if ($request->getUri()->getHost() === 'hooks.example.com') {
                $elapsedNanoseconds += (int) ($options['timeout'] * 1_000_000_000);
                $this->transfer->failWithCurlError(28);
            } else {
                $healthyStartedAt = $elapsedNanoseconds;
            }

            return ($this->transfer)($request, $options);
        },
    ));
    $worker = coordinatorWithMonotonicClock(function () use (&$elapsedNanoseconds): int {
        return $elapsedNanoseconds;
    });

    expect($worker->work(4, $maxSeconds))->toBe($expectedAttempts)
        ->and($healthyDelivery->refresh()->status)->toBe(WebhookDeliveryStatusEnum::Delivered)
        ->and($healthyStartedAt)->toBe($deliveryBoundNanoseconds)
        ->and(WebhookDeliveryAttempt::query()->where('error_code', 'timeout')->count())->toBe($expectedAttempts - 1)
        ->and($deferredDelivery->refresh()->attempts_count)->toBe(0);
})->with([
    // A shared send may use a sixth of the run budget, but at least the
    // connect timeout (3 s); a timed-out endpoint waits for the next run.
    'a configured run budget' => [6, 3_000_000_000, 3],
    'the deployment webhook deadline' => [null, 15_000_000_000, 4],
]);

it('delivers ten four-second sends within one run', function (bool $hasQuietOrganisation): void {
    $busyOrganisation = (string) Str::uuid();
    $quietOrganisation = (string) Str::uuid();

    foreach (range(1, 10) as $endpointNumber) {
        deliveryEndpoint(['organisation_id' => $busyOrganisation, 'url' => "https://hooks.example.com/receiver-{$endpointNumber}"]);
    }

    coordinator()->dispatch(invoicePaidMessage('msg_busy'), organisationId: $busyOrganisation);

    if ($hasQuietOrganisation) {
        deliveryEndpoint(['organisation_id' => $quietOrganisation, 'url' => 'https://other.example.com/receive']);
        WebhookDelivery::query()->update(['next_attempt_at' => '2026-11-23 09:00:00']);
        coordinator()->dispatch(invoicePaidMessage('msg_quiet'), organisationId: $quietOrganisation);
    }

    $elapsedNanoseconds = 0;
    $quietStartedAt = null;
    $this->app->instance(PinnedHttpClient::class, PinnedHttpClient::forTesting(
        new HttpFactory,
        new RemoteUrlGuard($this->hostResolver),
        $this->app->make(OutboundHttpLimits::class),
        $this->clock,
        function ($request, array $options) use (&$elapsedNanoseconds, &$quietStartedAt) {
            if ($request->getUri()->getHost() === 'other.example.com') {
                $quietStartedAt = $elapsedNanoseconds;
            }

            if ($options['timeout'] < 4) {
                $this->transfer->failWithCurlError(28);
            }

            $elapsedNanoseconds += (int) (min($options['timeout'], 4) * 1_000_000_000);

            return ($this->transfer)($request, $options);
        },
    ));
    $worker = coordinatorWithMonotonicClock(function () use (&$elapsedNanoseconds): int {
        return $elapsedNanoseconds;
    });

    $expectedDeliveries = $hasQuietOrganisation ? 11 : 10;

    expect($worker->work(50, 60))->toBe($expectedDeliveries)
        ->and($quietStartedAt)->toBe($hasQuietOrganisation ? 4_000_000_000 : null)
        ->and($elapsedNanoseconds)->toBe($expectedDeliveries * 4_000_000_000)
        ->and(WebhookDelivery::query()->where('status', WebhookDeliveryStatusEnum::Delivered)->count())->toBe($expectedDeliveries);
})->with(['one organisation' => [false], 'with a quiet organisation' => [true]]);

it('meters organisations even when several of their endpoints time out', function (int $slowEndpointCount, bool $hasFastFirstTurn, array $expectedTimeoutStarts, int $expectedHealthyFinish): void {
    $slowOrganisation = (string) Str::uuid();
    $healthyOrganisation = (string) Str::uuid();

    if ($hasFastFirstTurn) {
        deliveryEndpoint(['organisation_id' => $slowOrganisation, 'url' => 'https://other.example.com/first-turn']);
    }

    foreach (range(1, $slowEndpointCount) as $endpointNumber) {
        deliveryEndpoint(['organisation_id' => $slowOrganisation, 'url' => "https://hooks.example.com/receiver-{$endpointNumber}"]);
    }

    foreach (range(1, 10) as $endpointNumber) {
        deliveryEndpoint(['organisation_id' => $healthyOrganisation, 'url' => "https://other.example.com/receiver-{$endpointNumber}"]);
    }

    coordinator()->dispatch(invoicePaidMessage('msg_old'), organisationId: $slowOrganisation);
    WebhookDelivery::query()->update(['next_attempt_at' => '2026-11-23 09:00:00']);
    coordinator()->dispatch(invoicePaidMessage('msg_healthy_first'), organisationId: $healthyOrganisation);
    coordinator()->dispatch(invoicePaidMessage('msg_healthy_second'), organisationId: $healthyOrganisation);

    $elapsedNanoseconds = 0;
    $timeoutStarts = [];
    $lastHealthyFinishedAt = null;
    $this->app->instance(PinnedHttpClient::class, PinnedHttpClient::forTesting(
        new HttpFactory,
        new RemoteUrlGuard($this->hostResolver),
        $this->app->make(OutboundHttpLimits::class),
        $this->clock,
        function ($request, array $options) use (&$elapsedNanoseconds, &$timeoutStarts, &$lastHealthyFinishedAt) {
            if ($request->getUri()->getHost() === 'hooks.example.com') {
                $timeoutStarts[] = $elapsedNanoseconds;
                $elapsedNanoseconds += (int) ($options['timeout'] * 1_000_000_000);
                $this->transfer->failWithCurlError(28);
            } else {
                $elapsedNanoseconds += 1_000_000_000;

                if ($request->getUri()->getPath() !== '/first-turn') {
                    $lastHealthyFinishedAt = $elapsedNanoseconds;
                }
            }

            return ($this->transfer)($request, $options);
        },
    ));
    $worker = coordinatorWithMonotonicClock(function () use (&$elapsedNanoseconds): int {
        return $elapsedNanoseconds;
    });

    $worker->work(200, 60);

    expect(WebhookDelivery::query()->where('organisation_id', $healthyOrganisation)->where('status', WebhookDeliveryStatusEnum::Delivered)->count())->toBe(20)
        ->and($timeoutStarts)->toBe($expectedTimeoutStarts)
        ->and($lastHealthyFinishedAt)->toBe($expectedHealthyFinish)
        ->and($elapsedNanoseconds)->toBeLessThanOrEqual(60_000_000_000);
})->with([
    // Each timeout uses its 10-second share of the 60-second run; after one,
    // the organisation's other endpoints wait for the next batch, which comes
    // at once because the batch held only slow-lane work.
    'one endpoint' => [1, false, [0], 30_000_000_000],
    'five endpoints' => [5, false, [0, 20_000_000_000, 40_000_000_000, 50_000_000_000], 40_000_000_000],
    'ten endpoints' => [10, false, [0, 20_000_000_000, 40_000_000_000, 50_000_000_000], 40_000_000_000],
    'a fast first turn' => [5, true, [2_000_000_000, 22_000_000_000, 41_000_000_000], 41_000_000_000],
]);

it('charges near-deadline successes and errors the same worker time', function (int $slowStatus, int $healthyDuration, int $firstHealthyTurns, int $secondHealthyTurns, int $expectedHealthyDeliveries): void {
    $slowOrganisation = (string) Str::uuid();
    $healthyOrganisation = (string) Str::uuid();

    foreach (range(1, 10) as $endpointNumber) {
        deliveryEndpoint(['organisation_id' => $slowOrganisation, 'url' => "https://hooks.example.com/receiver-{$endpointNumber}"]);
        deliveryEndpoint(['organisation_id' => $healthyOrganisation, 'url' => "https://other.example.com/receiver-{$endpointNumber}"]);
    }

    coordinator()->dispatch(invoicePaidMessage('msg_old'), organisationId: $slowOrganisation);
    WebhookDelivery::query()->update(['next_attempt_at' => '2026-11-23 09:00:00']);
    coordinator()->dispatch(invoicePaidMessage('msg_healthy_first'), organisationId: $healthyOrganisation);
    coordinator()->dispatch(invoicePaidMessage('msg_healthy_second'), organisationId: $healthyOrganisation);

    $elapsedNanoseconds = 0;
    $slowStarts = [];
    // Just inside the 10-second share of a shared 60-second run.
    $slowDuration = 9_990_000_000;
    $this->app->instance(PinnedHttpClient::class, PinnedHttpClient::forTesting(
        new HttpFactory,
        new RemoteUrlGuard($this->hostResolver),
        $this->app->make(OutboundHttpLimits::class),
        $this->clock,
        function ($request, array $options) use (&$elapsedNanoseconds, &$slowStarts, $slowStatus, $healthyDuration, $slowDuration) {
            $isSlow = $request->getUri()->getHost() === 'hooks.example.com';
            $duration = $isSlow ? $slowDuration : $healthyDuration;
            $transportBudget = (int) round($options['timeout'] * 1_000_000_000);

            if ($isSlow) {
                $slowStarts[] = $elapsedNanoseconds;
            }

            $elapsedNanoseconds += min($duration, $transportBudget);

            if ($transportBudget < $duration) {
                $this->transfer->failWithCurlError(28);
            } elseif ($isSlow && $slowStatus === 0) {
                $this->transfer->failWithCurlError(56);
            } elseif ($isSlow) {
                $this->transfer->respond($slowStatus);
            }

            return ($this->transfer)($request, $options);
        },
    ));
    $worker = coordinatorWithMonotonicClock(function () use (&$elapsedNanoseconds): int {
        return $elapsedNanoseconds;
    });

    $worker->work(200, 60);

    // Both healthy backlogs need more than the default webhook send deadline
    // in aggregate.
    expect(WebhookDelivery::query()->where('organisation_id', $healthyOrganisation)->where('status', WebhookDeliveryStatusEnum::Delivered)->count())->toBe($expectedHealthyDeliveries)
        ->and($slowStarts)->toBe([0, $slowDuration + $firstHealthyTurns * $healthyDuration, 2 * $slowDuration + $secondHealthyTurns * $healthyDuration])
        // No send starts without its whole share left, so the run ends early.
        ->and($elapsedNanoseconds)->toBe(3 * $slowDuration + $expectedHealthyDeliveries * $healthyDuration);
})->with([
    'success beside 1.5-second receivers' => [200, 1_500_000_000, 7, 14, 14],
    'success beside 2-second receivers' => [200, 2_000_000_000, 5, 10, 11],
    'server error beside 1.5-second receivers' => [500, 1_500_000_000, 7, 14, 14],
    'server error beside 2-second receivers' => [500, 2_000_000_000, 5, 10, 11],
    'reset beside 1.5-second receivers' => [0, 1_500_000_000, 7, 14, 14],
    'reset beside 2-second receivers' => [0, 2_000_000_000, 5, 10, 11],
]);

it('breaks equal worker time by the oldest due delivery', function (): void {
    $laterOrganisation = (string) Str::uuid();
    $earlierOrganisation = (string) Str::uuid();
    deliveryEndpoint(['organisation_id' => $laterOrganisation, 'url' => 'https://other.example.com/receive']);
    deliveryEndpoint(['organisation_id' => $earlierOrganisation, 'last_success_at' => '2026-11-23 09:30:00']);
    coordinator()->dispatch(invoicePaidMessage('msg_later'), organisationId: $laterOrganisation);
    [$earlierDelivery] = coordinator()->dispatch(invoicePaidMessage('msg_earlier'), organisationId: $earlierOrganisation)->all();
    $earlierDelivery->forceFill(['next_attempt_at' => '2026-11-23 09:00:00'])->save();

    expect(coordinatorWithMonotonicClock(static fn (): int => 0)->work(2))->toBe(2)
        ->and($this->transfer->requests[0]->getUri()->getHost())->toBe('hooks.example.com')
        ->and($this->transfer->requests[1]->getUri()->getHost())->toBe('other.example.com');
});

it('leaves other due deliveries at a timed-out endpoint for a later run', function (): void {
    $timedOutEndpoint = deliveryEndpoint(['max_concurrency' => 3]);
    $healthyEndpoint = deliveryEndpoint(['url' => 'https://other.example.com/receive'], ['invoice.voided']);
    coordinator()->dispatch(invoicePaidMessage('msg_first'));
    coordinator()->dispatch(invoicePaidMessage('msg_second'));
    coordinator()->dispatch(new WebhookMessage('msg_other', 'invoice.voided', new DateTimeImmutable, []));
    $this->transfer->failWithCurlError(28);

    expect(coordinator()->work(10))->toBe(2)
        ->and($timedOutEndpoint->deliveries()->where('event_id', 'msg_second')->sole()->attempts_count)->toBe(0)
        ->and($healthyEndpoint->deliveries()->sole()->status)->toBe(WebhookDeliveryStatusEnum::Delivered)
        // Paused for 30 seconds after the timeout.
        ->and(coordinator()->work(10))->toBe(0);

    CarbonImmutable::setTestNow(CarbonImmutable::now()->addSeconds(30));

    // The second delivery, and the first one's retry.
    expect(coordinator()->work(10))->toBe(2)
        ->and($timedOutEndpoint->deliveries()->where('event_id', 'msg_second')->sole()->status)->toBe(WebhookDeliveryStatusEnum::Delivered);
});

it('rotates first turns across single-attempt runs', function (): void {
    $firstOrganisation = (string) Str::uuid();
    $secondOrganisation = (string) Str::uuid();
    deliveryEndpoint(['organisation_id' => $firstOrganisation]);
    deliveryEndpoint(['organisation_id' => $firstOrganisation]);
    deliveryEndpoint(['organisation_id' => $secondOrganisation, 'url' => 'https://other.example.com/receive']);
    coordinator()->dispatch(invoicePaidMessage('msg_old'), organisationId: $firstOrganisation);
    WebhookDelivery::query()->update(['next_attempt_at' => '2026-11-23 09:00:00']);
    [$healthyDelivery] = coordinator()->dispatch(invoicePaidMessage('msg_new'), organisationId: $secondOrganisation)->all();
    $this->transfer->failWithCurlError(28);

    expect(coordinator()->work(1))->toBe(1)
        ->and($healthyDelivery->refresh()->attempts_count)->toBe(0)
        ->and(coordinator()->work(1))->toBe(1)
        ->and($healthyDelivery->refresh()->status)->toBe(WebhookDeliveryStatusEnum::Delivered);
});

it('gives an organisation its first eligible turn when its older endpoints have no capacity', function (): void {
    $firstOrganisation = (string) Str::uuid();
    $secondOrganisation = (string) Str::uuid();

    foreach (range(1, 4) as $endpointNumber) {
        deliveryEndpoint(['organisation_id' => $firstOrganisation]);
        deliveryEndpoint(['organisation_id' => $secondOrganisation, 'max_concurrency' => 0]);
    }

    coordinator()->dispatch(invoicePaidMessage('msg_old'), organisationId: $firstOrganisation);
    coordinator()->dispatch(invoicePaidMessage('msg_paused'), organisationId: $secondOrganisation);
    WebhookDelivery::query()->update(['next_attempt_at' => '2026-11-23 09:00:00']);
    $healthyEndpoint = deliveryEndpoint(['organisation_id' => $secondOrganisation, 'url' => 'https://other.example.com/receive']);
    coordinator()->dispatch(invoicePaidMessage('msg_new'), organisationId: $secondOrganisation);

    expect(coordinator()->work(2))->toBe(2)
        ->and($healthyEndpoint->deliveries()->sole()->status)->toBe(WebhookDeliveryStatusEnum::Delivered);
});

it('does not send to an endpoint disabled after the batch was selected', function (): void {
    $first = deliveryEndpoint();
    $second = deliveryEndpoint(['url' => 'https://other.example.com/receive']);
    coordinator()->dispatch(invoicePaidMessage());
    $this->app->instance(PinnedHttpClient::class, PinnedHttpClient::forTesting(
        new HttpFactory,
        new RemoteUrlGuard($this->hostResolver),
        $this->app->make(OutboundHttpLimits::class),
        $this->clock,
        function ($request, array $options) use ($second) {
            WebhookEndpoint::query()->whereKey($second->id)->update(['is_active' => false]);

            return ($this->transfer)($request, $options);
        },
    ));
    $this->app->forgetInstance(WebhookDeliveryCoordinator::class);

    expect(coordinator()->work(50))->toBe(1)
        ->and($this->transfer->requests)->toHaveCount(1)
        ->and(WebhookDelivery::query()->where('endpoint_id', $first->id)->sole()->status)->toBe(WebhookDeliveryStatusEnum::Delivered);
});

it('reaches private hosts only for an endpoint set to, under a global setting that allows them', function (bool $isAllowedGlobally, ?bool $endpointSetting, ?string $errorCode): void {
    $this->app->instance(PinnedHttpClient::class, PinnedHttpClient::forTesting(
        new HttpFactory,
        new RemoteUrlGuard($this->hostResolver, allowPrivateHosts: $isAllowedGlobally),
        $this->app->make(OutboundHttpLimits::class),
        $this->clock,
        $this->transfer,
    ));
    $this->app->forgetInstance(WebhookDeliveryCoordinator::class);
    deliveryEndpoint(['url' => 'https://internal.example.com/hook', ...($endpointSetting === null ? [] : ['allow_private_hosts' => $endpointSetting])]);
    coordinator()->dispatch(invoicePaidMessage());

    coordinator()->work(50);

    expect(WebhookDeliveryAttempt::query()->sole()->error_code)->toBe($errorCode);
})->with([
    // A later change of the global setting must not open every endpoint left at its default.
    'allowed globally, the endpoint at its default' => [true, null, 'ssrf_refused'],
    'allowed globally, the endpoint refuses' => [true, false, 'ssrf_refused'],
    'allowed globally, the endpoint set to' => [true, true, null],
    'refused globally, the endpoint cannot widen' => [false, true, 'ssrf_refused'],
    'refused globally, the endpoint at its default' => [false, null, 'ssrf_refused'],
]);

it('never lets input set an endpoint private-host setting', function (): void {
    $endpoint = deliveryEndpoint(['url' => 'https://internal.example.com/hook']);
    $endpoint->fill(['allow_private_hosts' => true])->save();

    expect($endpoint->refresh()->allow_private_hosts)->toBeFalse();
});

it('honours the first Retry-After when the header is repeated', function (): void {
    deliveryEndpoint();
    $this->transfer->respond(503, ['Retry-After' => ['120', '120']]);
    coordinator()->dispatch(invoicePaidMessage());

    coordinator()->work(50);

    expect(onlyDelivery()->next_attempt_at?->toDateTimeString())->toBe('2026-11-23 10:02:00');
});

it('records which secrets signed an attempt whose transport failed after sending', function (): void {
    $endpoint = deliveryEndpoint();
    $this->transfer->failToConnect();
    coordinator()->dispatch(invoicePaidMessage());

    coordinator()->work(50);

    expect(WebhookDeliveryAttempt::query()->sole()->secret_public_ids)->toBe([$endpoint->secrets()->sole()->public_id]);
});

/**
 * An exception handler that only remembers what it was asked to report.
 */
function reportingSpy(): ExceptionHandler
{
    return new class implements ExceptionHandler
    {
        /** @var list<Throwable> */
        public array $reported = [];

        public function report(Throwable $e): void
        {
            $this->reported[] = $e;
        }

        public function shouldReport(Throwable $e): bool
        {
            return true;
        }

        public function render($request, Throwable $e)
        {
            throw $e;
        }

        public function renderForConsole($output, Throwable $e): void {}
    };
}

it('reports a delivery whose attempt cannot be stored at all, and carries on with the batch', function (): void {
    $spy = reportingSpy();
    $this->app->instance(ExceptionHandler::class, $spy);
    $this->app->forgetInstance(WebhookDeliveryCoordinator::class);
    $unrecordable = deliveryEndpoint();
    $healthy = deliveryEndpoint(['url' => 'https://other.example.com/receive']);
    coordinator()->dispatch(invoicePaidMessage());
    WebhookDeliveryAttempt::creating(function (WebhookDeliveryAttempt $attempt) use ($unrecordable): void {
        if ($attempt->delivery->endpoint_id === $unrecordable->id) {
            throw new RuntimeException('The database is gone.');
        }
    });

    expect(coordinator()->work(50))->toBe(2)
        ->and($spy->reported)->toHaveCount(1)
        ->and($spy->reported[0]->getMessage())->toBe('The database is gone.')
        ->and(WebhookDelivery::query()->where('endpoint_id', $healthy->id)->sole()->status)->toBe(WebhookDeliveryStatusEnum::Delivered);
});

it('reports a failed lease and continues with the next delivery in the batch', function (): void {
    $spy = reportingSpy();
    $this->app->instance(ExceptionHandler::class, $spy);
    deliveryEndpoint();
    deliveryEndpoint(['url' => 'https://other.example.com/receive']);
    $first = coordinator()->dispatch(invoicePaidMessage())->firstOrFail();
    DB::connection()->beforeExecuting(static function (string $query, array $bindings) use ($first): void {
        if (str_starts_with($query, 'update ') && str_contains($query, 'claimed_until') && ($bindings[0] ?? null) instanceof DateTimeInterface && in_array($first->id, $bindings, true)) {
            throw new RuntimeException('Lease write failed.');
        }
    });

    expect(coordinator()->work(50))->toBe(1)
        ->and($spy->reported)->toHaveCount(1)
        ->and($spy->reported[0]->getMessage())->toBe('Lease write failed.')
        ->and($first->refresh()->claimed_until)->toBeNull()
        ->and($first->status)->toBe(WebhookDeliveryStatusEnum::Pending)
        ->and($this->transfer->requests)->toHaveCount(1)
        ->and($this->transfer->requests[0]->getUri()->getHost())->toBe('other.example.com');
});

it('reports nothing for a delivery deleted while it was being sent', function (): void {
    $spy = reportingSpy();
    $this->app->instance(ExceptionHandler::class, $spy);
    deliveryEndpoint();
    coordinator()->dispatch(invoicePaidMessage());
    $this->app->instance(PinnedHttpClient::class, PinnedHttpClient::forTesting(
        new HttpFactory,
        new RemoteUrlGuard($this->hostResolver),
        $this->app->make(OutboundHttpLimits::class),
        $this->clock,
        function ($request, array $options) {
            WebhookDelivery::query()->delete();

            return ($this->transfer)($request, $options);
        },
    ));
    $this->app->forgetInstance(WebhookDeliveryCoordinator::class);

    coordinator()->work(50);

    expect($spy->reported)->toBe([]);
});

it('sends equally due deliveries of two endpoints in delivery id order', function (): void {
    deliveryEndpoint(eventTypes: ['invoice.voided']);
    deliveryEndpoint(['url' => 'https://other.example.com/receive']);
    // The second endpoint's delivery is created first, so it has the lower id.
    coordinator()->dispatch(invoicePaidMessage());
    coordinator()->dispatch(new WebhookMessage('msg_voided', 'invoice.voided', new DateTimeImmutable('2026-11-23 09:59:00'), []));
    WebhookDelivery::query()->update(['next_attempt_at' => '2026-11-23 09:00:00']);

    coordinator()->work(50);

    expect(array_map(static fn ($request): string => $request->getUri()->getHost(), $this->transfer->requests))
        ->toBe(['other.example.com', 'hooks.example.com']);
});

it('records the kind of a transport error as the attempt error code', function (int $curlErrno, string $errorCode, string $errorMessage): void {
    deliveryEndpoint();
    $this->transfer->failWithCurlError($curlErrno);
    coordinator()->dispatch(invoicePaidMessage());

    coordinator()->work(50);
    $attempt = WebhookDeliveryAttempt::query()->sole();

    expect($attempt->status)->toBe(WebhookAttemptStatusEnum::Failed)
        ->and($attempt->error_code)->toBe($errorCode)
        ->and($attempt->error_message)->toBe($errorMessage);
})->with([
    'connection refused' => [7, 'connection', 'Outbound request failed: connection error.'],
    'timeout' => [28, 'timeout', 'Outbound request failed: timeout.'],
    'TLS' => [35, 'tls', 'Outbound request failed: TLS error.'],
    'DNS' => [6, 'dns', 'Outbound request failed: DNS error.'],
]);

it('keeps "transport" for a client refusal that has no transport kind', function (): void {
    config()->set('outbound.http.max_response_bytes', 10);
    $this->app->forgetInstance(WebhookDeliveryCoordinator::class);
    deliveryEndpoint();
    $this->transfer->respond(200, ['Content-Length' => '100'], str_repeat('a', 100));
    coordinator()->dispatch(invoicePaidMessage());

    coordinator()->work(50);

    expect(WebhookDeliveryAttempt::query()->sole()->error_code)->toBe('transport')
        ->and(WebhookDeliveryAttempt::query()->sole()->error_message)->toBe('Response exceeds max_response_bytes.');
});

it('counts an error response over the size limit as a failure of the receiver', function (): void {
    $spy = reportingSpy();
    $this->app->instance(ExceptionHandler::class, $spy);
    $endpoint = deliveryEndpoint();
    $this->transfer->failAfterResponse(500, 'receiver-secret', 'Transfer aborted.', new OutboundHttpException('Response exceeds max_response_bytes.'));
    coordinator()->dispatch(invoicePaidMessage());

    coordinator()->work(50);

    $attempt = WebhookDeliveryAttempt::query()->sole();
    expect($attempt->status)->toBe(WebhookAttemptStatusEnum::Failed)
        ->and($attempt->error_code)->toBe('transport')
        ->and($attempt->error_message)->toBe('Response exceeds max_response_bytes.')
        ->and($endpoint->refresh()->consecutive_failures)->toBe(1)
        ->and($spy->reported)->toBe([]);
});

/*
 * An exhausted delivery is announced, public ids and the
 * reason only.
 */

it('announces a delivery the attempt left exhausted, and only then', function (): void {
    $failedEvents = [];
    app(Dispatcher::class)->listen(WebhookDeliveryFailedEvent::class, function (WebhookDeliveryFailedEvent $event) use (&$failedEvents): void {
        $failedEvents[] = $event;
    });
    $endpoint = deliveryEndpoint(['max_attempts' => 2]);
    $this->transfer->respond(500)->respond(500);
    coordinator()->dispatch(invoicePaidMessage());

    coordinator()->work(50);

    expect($failedEvents)->toBe([]);

    CarbonImmutable::setTestNow('2026-11-23 10:00:05');
    coordinator()->work(50);

    expect($failedEvents)->toHaveCount(1)
        ->and($failedEvents[0]->deliveryPublicId)->toBe(onlyDelivery()->public_id)
        ->and($failedEvents[0]->endpointPublicId)->toBe($endpoint->public_id)
        ->and($failedEvents[0]->eventType)->toBe('invoice.paid')
        ->and($failedEvents[0]->reason)->toBe(WebhookExhaustedReasonEnum::MaxAttempts)
        ->and($failedEvents[0]->attempts)->toBe(2)
        ->and($failedEvents[0]->failedAt->toDateTimeString())->toBe('2026-11-23 10:00:05');
});

it('announces a delivery a 410 Gone exhausted, with that reason', function (): void {
    $failedEvents = [];
    app(Dispatcher::class)->listen(WebhookDeliveryFailedEvent::class, function (WebhookDeliveryFailedEvent $event) use (&$failedEvents): void {
        $failedEvents[] = $event;
    });
    deliveryEndpoint();
    $this->transfer->respond(410);
    coordinator()->dispatch(invoicePaidMessage());

    coordinator()->work(50);

    expect($failedEvents)->toHaveCount(1)
        ->and($failedEvents[0]->reason)->toBe(WebhookExhaustedReasonEnum::Gone)
        ->and($failedEvents[0]->attempts)->toBe(1);
});

it('refuses a legacy profile stored in a carried-forward beta schema', function (): void {
    Schema::table('webhook_endpoints', function (Blueprint $table): void {
        $table->string('legacy_profile', 64)->nullable();
    });

    try {
        $endpoint = deliveryEndpoint();
        DB::table('webhook_endpoints')->where('id', $endpoint->id)->update(['legacy_profile' => 'legacy-1']);
        coordinator()->dispatch(invoicePaidMessage());

        expect(coordinator()->work(50))->toBe(1);

        $attempt = WebhookDeliveryAttempt::query()->sole();

        expect($this->transfer->requests)->toBe([])
            ->and($attempt->status)->toBe(WebhookAttemptStatusEnum::Refused)
            ->and($attempt->error_code)->toBe('legacy_profile')
            ->and($attempt->error_message)->toBe('Webhook endpoint still names a removed legacy profile.')
            ->and(onlyDelivery()->payload)->toBe(invoicePaidMessage()->toPayloadJson());
    } finally {
        Schema::table('webhook_endpoints', function (Blueprint $table): void {
            $table->dropColumn('legacy_profile');
        });
    }
});

/*
 * Excubia adoption: a delivered webhook is announced, like an exhausted one.
 */

/**
 * @param  list<WebhookDeliveredEvent>  $deliveredEvents  filled as the events arrive
 */
function listenForDeliveredEvents(array &$deliveredEvents): void
{
    app(Dispatcher::class)->listen(WebhookDeliveredEvent::class, function (WebhookDeliveredEvent $event) use (&$deliveredEvents): void {
        $deliveredEvents[] = $event;
    });
}

it('announces a delivered webhook with its ids and the attempt that delivered it', function (): void {
    $deliveredEvents = [];
    listenForDeliveredEvents($deliveredEvents);
    $endpoint = deliveryEndpoint();
    $this->transfer->respond(503)->respond(200);
    coordinator()->dispatch(invoicePaidMessage());

    coordinator()->work(50);

    expect($deliveredEvents)->toBe([]);

    CarbonImmutable::setTestNow('2026-11-23 10:00:05');
    coordinator()->work(50);

    expect($deliveredEvents)->toHaveCount(1)
        ->and($deliveredEvents[0]->deliveryPublicId)->toBe(onlyDelivery()->public_id)
        ->and($deliveredEvents[0]->eventId)->toBe('msg_2KWPBgLlAfxdpx2AI54pPJ85f4W')
        ->and($deliveredEvents[0]->endpointPublicId)->toBe($endpoint->public_id)
        ->and($deliveredEvents[0]->attempt)->toBe(2)
        ->and($deliveredEvents[0]->deliveredAt->toDateTimeString())->toBe('2026-11-23 10:00:05')
        ->and($deliveredEvents[0])->toBeInstanceOf(ShouldDispatchAfterCommit::class);
});

it('announces no delivery that an outer transaction rolls back', function (): void {
    $deliveredEvents = [];
    listenForDeliveredEvents($deliveredEvents);
    deliveryEndpoint();
    coordinator()->dispatch(invoicePaidMessage());

    try {
        DB::transaction(function (): void {
            coordinator()->work(50);

            throw new RuntimeException('roll back');
        });
    } catch (RuntimeException) {
    }

    expect($this->transfer->requests)->toHaveCount(1)
        ->and($deliveredEvents)->toBe([]);
});

/*
 * Signaculum adoption: a run bounded in time as well as in count.
 */

/**
 * @param  list<int>|null  $readings  nanosecond readings in order; else one second per read
 */
function coordinatorOnAClockThatTicksPerRead(?array $readings = null): WebhookDeliveryCoordinator
{
    $seconds = 0;

    // One second per read, including the attempt's worker time and send time.
    return coordinatorWithMonotonicClock(function () use (&$seconds, &$readings): int {
        return $readings === null ? $seconds++ * 1_000_000_000 : (int) array_shift($readings);
    });
}

/** @param Closure(): int $clock */
function coordinatorWithMonotonicClock(Closure $clock): WebhookDeliveryCoordinator
{
    return new WebhookDeliveryCoordinator(
        app(DatabaseDeliveryStore::class),
        app(WebhookSecretResolverContract::class),
        app(StandardWebhookSigner::class),
        app(PinnedHttpClient::class),
        app(RetryPolicy::class),
        app(OutboundHttpLimits::class),
        timeoutSeconds: 15,
        connectTimeoutSeconds: 3,
        defaultRetryPreset: WebhookRetryPresetEnum::Standard,
        defaultMaxConcurrency: 10,
        maxResponseBytes: 1_048_576,
        exceptionHandler: app(ExceptionHandler::class),
        disablePolicy: app(EndpointDisablePolicy::class),
        events: app(Dispatcher::class),
        userPublicIdResolver: app(UserPublicIdResolverContract::class),
        nanosecondClock: $clock,
    );
}

it('starts an attempt a nanosecond before the budget ends, and none at its end', function (): void {
    deliveryEndpoint(['max_concurrency' => 10]);

    foreach (range(1, 3) as $number) {
        coordinator()->dispatch(invoicePaidMessage("msg_{$number}"));
    }

    // The run's start, the first check, the attempt's start and end, its final charge, the second check.
    expect(coordinatorOnAClockThatTicksPerRead([0, 999_999_999, 999_999_999, 999_999_999, 999_999_999, 1_000_000_000])->work(50, 1))->toBe(1)
        ->and($this->transfer->requests)->toHaveCount(1);
});

it('starts no new attempt once the time budget is spent', function (?int $maxSeconds, int $expectedAttempts): void {
    deliveryEndpoint(['max_concurrency' => 10]);

    foreach (range(1, 5) as $number) {
        coordinator()->dispatch(invoicePaidMessage("msg_{$number}"));
    }

    expect(coordinatorOnAClockThatTicksPerRead()->work(50, $maxSeconds))->toBe($expectedAttempts)
        ->and($this->transfer->requests)->toHaveCount($expectedAttempts);
})->with([
    'no budget' => [null, 5],
    'spent exactly at the fourth check' => [13, 3],
    'a second more' => [14, 4],
]);

it('refuses a time budget below one second', function (): void {
    coordinator()->work(50, 0);
})->throws(InvalidArgumentException::class, 'The work time budget must be at least 1 second.');

it('takes the time budget from the command', function (): void {
    foreach (['soon', '0'] as $refused) {
        $this->artisan('outbound:work-deliveries', ['--max-seconds' => $refused])
            ->expectsOutput('The --max-seconds option must be a positive integer.')
            ->assertFailed();
    }

    $this->artisan('outbound:work-deliveries', ['--max-seconds' => '1'])->assertSuccessful();
});
