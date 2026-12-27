<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\ServiceProvider;
use Qiick\Outbound\Contracts\HostResolverContract;
use Qiick\Outbound\Contracts\MetadataPolicyContract;
use Qiick\Outbound\Contracts\SeenWebhookIdStoreContract;
use Qiick\Outbound\Contracts\WebhookEndpointNoticeRecipientsContract;
use Qiick\Outbound\Contracts\WebhookSecretResolverContract;
use Qiick\Outbound\Delivery\WebhookDeliveryCoordinator;
use Qiick\Outbound\Enums\WebhookAttemptStatusEnum;
use Qiick\Outbound\Events\WebhookEndpointDisabledEvent;
use Qiick\Outbound\Http\HttpRequestOptions;
use Qiick\Outbound\Http\OutboundHttpException;
use Qiick\Outbound\Http\OutboundHttpLimits;
use Qiick\Outbound\Http\OutboundRequest;
use Qiick\Outbound\Http\PinnedHttpClient;
use Qiick\Outbound\Laravel\OutboundServiceProvider;
use Qiick\Outbound\Listeners\NotifyWebhookEndpointOwnerListener;
use Qiick\Outbound\Models\WebhookDeliveryAttempt;
use Qiick\Outbound\Models\WebhookEndpoint;
use Qiick\Outbound\Ssrf\DnsHostResolver;
use Qiick\Outbound\Ssrf\RemoteUrlGuard;
use Qiick\Outbound\Ssrf\UrlGuardOptions;
use Qiick\Outbound\Testing\FakeHostResolver;
use Qiick\Outbound\Tests\Support\RecordingTransferHandler;
use Qiick\Outbound\Webhooks\CacheSeenWebhookIdStore;
use Qiick\Outbound\Webhooks\DatabaseWebhookSecretResolver;
use Qiick\Outbound\Webhooks\SecretRotator;
use Qiick\Outbound\Webhooks\StandardWebhookSigner;
use Qiick\Outbound\Webhooks\StandardWebhookVerifier;
use Qiick\Outbound\Webhooks\UnsupportedWebhookIdCacheStoreException;
use Qiick\Outbound\Webhooks\WebhookException;
use Qiick\Outbound\Webhooks\WebhookIdClaim;
use Qiick\Outbound\Webhooks\WebhookMessage;
use Qiick\Outbound\Webhooks\WebhookSecret;

it('blocks stray HTTP requests and processes on each test application', function (): void {
    expect(Http::preventingStrayRequests())->toBeTrue()
        ->and(Process::preventingStrayProcesses())->toBeTrue()
        ->and(Process::isRecording())->toBeTrue();

    $this->refreshApplication();

    expect(Http::preventingStrayRequests())->toBeTrue()
        ->and(Process::preventingStrayProcesses())->toBeTrue()
        ->and(Process::isRecording())->toBeTrue();
});

it('merges the package defaults into the outbound config', function (): void {
    expect(config('outbound'))->toMatchArray([
        'migrations' => [
            'load' => true,
        ],
        'encryption' => [
            'previous_keys' => null,
            'should_accept_legacy' => false,
        ],
        'ssrf' => [
            'allow_private_hosts' => false,
            'https_only' => true,
        ],
        'http' => [
            'timeout_seconds' => 5,
            'connect_timeout_seconds' => 3,
            'max_timeout_seconds' => 60,
            'max_connect_timeout_seconds' => 30,
            'total_deadline_seconds' => 30,
            'max_response_bytes' => 1_048_576,
            'egress_proxy' => null,
        ],
        'webhooks' => [
            'replay_tolerance_seconds' => 300,
            'max_payload_bytes' => 1_048_576,
            'max_signatures' => 8,
            'max_secrets' => 4,
            'secret_rotation_grace_seconds' => 86_400,
            'retry_preset' => 'standard',
            'retry_jitter_seconds' => 30,
            'timeout_seconds' => 15,
            'retry_after_cap_seconds' => 86_400,
            'default_max_concurrency' => 2,
            'max_attempts' => 10,
            'max_concurrency' => 10,
            'payload_retention_days' => 30,
            'delivery_retention_days' => 90,
            'schedule' => true,
            'auto_disable' => [
                'endpoint_url' => null,
            ],
            'scope_column' => null,
            'users_table' => 'users',
        ],
    ]);
});

it('uses the configured timeouts when the container client sends without explicit request options', function (): void {
    config()->set('outbound.http.timeout_seconds', 8);
    config()->set('outbound.http.connect_timeout_seconds', 2);
    $this->app->instance(HostResolverContract::class, new FakeHostResolver(answers: ['example.com' => ['93.184.216.34']]));
    $this->app->forgetInstance(RemoteUrlGuard::class);
    $this->app->forgetInstance(PinnedHttpClient::class);
    $client = $this->app->make(PinnedHttpClient::class);
    $transfer = new RecordingTransferHandler;
    (new ReflectionProperty(PinnedHttpClient::class, 'transferHandler'))->setValue($client, $transfer(...));
    $configure = static fn (OutboundRequest $request) => $request->accept('application/json');

    $client->send('GET', 'https://example.com', $configure);
    $client->send('GET', 'https://example.com', $configure, new HttpRequestOptions(timeoutSeconds: 4, connectTimeoutSeconds: 1));

    expect($transfer->transportOptions[0])->toMatchArray(['timeout' => 8, 'connect_timeout' => 2])
        ->and($transfer->transportOptions[1])->toMatchArray(['timeout' => 4, 'connect_timeout' => 1])
        ->and(config()->has('outbound.http.max_redirects'))->toBeFalse();
});

it('applies the configured response size to a call with options of its own', function (): void {
    config()->set('outbound.http.max_response_bytes', 10);
    $this->app->instance(HostResolverContract::class, new FakeHostResolver(answers: ['example.com' => ['93.184.216.34']]));
    $this->app->forgetInstance(RemoteUrlGuard::class);
    $this->app->forgetInstance(OutboundHttpLimits::class);
    $this->app->forgetInstance(PinnedHttpClient::class);
    $client = $this->app->make(PinnedHttpClient::class);
    $transfer = (new RecordingTransferHandler)->respond(200, [], str_repeat('a', 11));
    (new ReflectionProperty(PinnedHttpClient::class, 'transferHandler'))->setValue($client, $transfer(...));
    $configure = static fn (OutboundRequest $request) => $request->accept('application/json');

    expect(fn () => $client->send('GET', 'https://example.com', $configure, new HttpRequestOptions(followRedirects: true, maxRedirects: 3)))
        ->toThrow(OutboundHttpException::class, 'Response exceeds max_response_bytes.')
        ->and(fn () => $client->send('GET', 'https://example.com', $configure, new HttpRequestOptions(maxResponseBytes: 11)))
        ->toThrow(InvalidArgumentException::class, 'Outbound response limit exceeds configured max_response_bytes.');
});

it('requires HTTPS for webhook deliveries using the container defaults', function (?bool $httpsOnly): void {
    $endpoint = WebhookEndpoint::query()->create(['url' => 'http://example.com/receive', 'https_only' => $httpsOnly]);
    $endpoint->subscriptions()->create(['event_type' => 'invoice.paid']);
    $this->app->make(SecretRotator::class)->issue($endpoint);

    $this->app->instance(HostResolverContract::class, new FakeHostResolver(answers: ['example.com' => ['93.184.216.34']]));
    $this->app->forgetInstance(RemoteUrlGuard::class);
    $this->app->forgetInstance(PinnedHttpClient::class);
    $client = $this->app->make(PinnedHttpClient::class);
    $http = (new ReflectionProperty(PinnedHttpClient::class, 'http'))->getValue($client);
    expect($http)->toBeInstanceOf(HttpFactory::class);
    $http->fake();

    $coordinator = $this->app->make(WebhookDeliveryCoordinator::class);
    $coordinator->dispatch(new WebhookMessage('msg_https', 'invoice.paid', new DateTimeImmutable, []));

    expect($coordinator->work(1))->toBe(1)
        ->and(WebhookDeliveryAttempt::query()->sole()->status)->toBe(WebhookAttemptStatusEnum::Refused);
    $http->assertNothingSent();
})->with(['inherit HTTPS' => [null], 'cannot loosen deployment policy' => [false]]);

it('applies deployment trust exceptions without lifting per-call restrictions or the metadata block', function (): void {
    $hostResolver = new FakeHostResolver(answers: ['lan.example' => ['10.0.0.2'], 'public.example' => ['93.184.216.34']]);
    $this->app->instance(HostResolverContract::class, $hostResolver);
    $this->app->forgetInstance(RemoteUrlGuard::class);
    $guard = $this->app->make(RemoteUrlGuard::class);

    expect($guard->tryAuthorize('https://lan.example', new UrlGuardOptions(allowPrivateHosts: true))['ok'])->toBeFalse()
        ->and($guard->tryAuthorize('http://public.example')['ok'])->toBeFalse();

    $this->configBeforeBoot = ['outbound.ssrf' => ['allow_private_hosts' => true, 'https_only' => false]];
    $this->refreshApplication();
    $this->app->instance(HostResolverContract::class, $hostResolver);
    $this->app->forgetInstance(RemoteUrlGuard::class);
    $guard = $this->app->make(RemoteUrlGuard::class);

    expect($guard->tryAuthorize('http://lan.example', new UrlGuardOptions(allowPrivateHosts: true))['ok'])->toBeTrue()
        ->and($guard->tryAuthorize('http://lan.example', new UrlGuardOptions(allowPrivateHosts: false))['ok'])->toBeFalse()
        ->and($guard->tryAuthorize('http://public.example', new UrlGuardOptions(httpsOnly: true))['ok'])->toBeFalse()
        ->and($guard->tryAuthorize('https://169.254.169.254', new UrlGuardOptions(allowPrivateHosts: true))['ok'])->toBeFalse();
});

it('lets an app publish the config file', function (): void {
    // A directory of its own: a file left in the shared Testbench app would break every later test process.
    $configPath = sys_get_temp_dir().'/outbound-config-'.bin2hex(random_bytes(4));
    $this->app->useConfigPath($configPath);
    $this->app->register(OutboundServiceProvider::class, force: true);

    try {
        $this->artisan('vendor:publish', ['--tag' => 'outbound-config', '--force' => true])->assertSuccessful()->run();

        expect("{$configPath}/outbound.php")->toBeFile()
            ->and(file_get_contents("{$configPath}/outbound.php"))->toBe(file_get_contents(dirname(__DIR__, 2).'/config/outbound.php'));
    } finally {
        $this->app->make('files')->deleteDirectory($configPath);
    }
});

it('binds HostResolverContract, RemoteUrlGuard, PinnedHttpClient and webhook signer/verifier as singletons', function (): void {
    expect($this->app->make(HostResolverContract::class))->toBeInstanceOf(DnsHostResolver::class)
        ->and($this->app->make(RemoteUrlGuard::class))->toBeInstanceOf(RemoteUrlGuard::class)
        ->and($this->app->make(RemoteUrlGuard::class))->toBe($this->app->make(RemoteUrlGuard::class))
        ->and($this->app->make(PinnedHttpClient::class))->toBeInstanceOf(PinnedHttpClient::class)
        ->and($this->app->make(PinnedHttpClient::class))->toBe($this->app->make(PinnedHttpClient::class))
        ->and($this->app->make(StandardWebhookSigner::class))->toBeInstanceOf(StandardWebhookSigner::class)
        ->and($this->app->make(StandardWebhookSigner::class))->toBe($this->app->make(StandardWebhookSigner::class))
        ->and($this->app->make(StandardWebhookVerifier::class))->toBeInstanceOf(StandardWebhookVerifier::class)
        ->and($this->app->make(StandardWebhookVerifier::class))->toBe($this->app->make(StandardWebhookVerifier::class))
        ->and($this->app->make(SeenWebhookIdStoreContract::class))->toBeInstanceOf(CacheSeenWebhookIdStore::class)
        ->and($this->app->make(SeenWebhookIdStoreContract::class))->toBe($this->app->make(SeenWebhookIdStoreContract::class));
});

it('fails clearly when resolving the verifier with ArrayStore outside testing', function (): void {
    $this->app->detectEnvironment(fn (): string => 'production');
    $this->app->forgetInstance(SeenWebhookIdStoreContract::class);
    $this->app->forgetInstance(StandardWebhookVerifier::class);

    expect(fn () => $this->app->make(StandardWebhookVerifier::class))
        ->toThrow(UnsupportedWebhookIdCacheStoreException::class, 'refuses ArrayStore outside tests');
});

it('binds the secret resolver and rotator as singletons', function (): void {
    expect($this->app->make(WebhookSecretResolverContract::class))->toBeInstanceOf(DatabaseWebhookSecretResolver::class)
        ->and($this->app->make(WebhookSecretResolverContract::class))->toBe($this->app->make(WebhookSecretResolverContract::class))
        ->and($this->app->make(SecretRotator::class))->toBe($this->app->make(SecretRotator::class));
});

it('configures the rotator grace period and secret cap from config', function (): void {
    CarbonImmutable::setTestNow('2026-11-23 10:00:00');
    config()->set('outbound.webhooks.secret_rotation_grace_seconds', 60);
    config()->set('outbound.webhooks.max_secrets', 2);
    // Boot already built the singleton (to check max_secrets); build it again.
    $this->app->forgetInstance(SecretRotator::class);
    $endpoint = WebhookEndpoint::query()->create(['url' => 'https://hooks.example.com/receive']);
    $rotator = $this->app->make(SecretRotator::class);
    $old = $rotator->issue($endpoint);
    $rotator->rotate($endpoint);

    expect($old->refresh()->expires_at?->toDateTimeString())->toBe('2026-11-23 10:01:00')
        ->and(fn () => $rotator->rotate($endpoint))
        ->toThrow(WebhookException::class, 'Rotating would exceed 2 signing secrets');

    CarbonImmutable::setTestNow();
});

it('boots with disabled legacy webhook defaults in an older published config', function (): void {
    $this->configBeforeBoot = [
        'outbound.webhooks.allow_raw_legacy_secret' => false,
        'outbound.webhooks.legacy_profiles' => [],
    ];

    $this->refreshApplication();

    expect($this->app->make(WebhookSecretResolverContract::class))->toBeInstanceOf(DatabaseWebhookSecretResolver::class);
});

it('refuses to boot with an active or invalid removed setting, naming the key', function (string $key, mixed $value): void {
    $this->configBeforeBoot = [$key => $value];

    expect(fn () => $this->refreshApplication())
        ->toThrow(InvalidArgumentException::class, "{$key} was removed.");

    $this->configBeforeBoot = [];
    $this->refreshApplication();
})->with([
    'raw secrets' => ['outbound.webhooks.allow_raw_legacy_secret', true],
    'a configured profile' => ['outbound.webhooks.legacy_profiles', ['old' => 'app.old-profile']],
    'an invalid switch' => ['outbound.webhooks.allow_raw_legacy_secret', 'false'],
    'an invalid profile map' => ['outbound.webhooks.legacy_profiles', 'old'],
]);

it('refuses to boot with a max_secrets above four', function (): void {
    $this->configBeforeBoot = ['outbound.webhooks.max_secrets' => 5];

    expect(fn () => $this->refreshApplication())->toThrow(WebhookException::class, 'max_secrets must be between 1 and 4');

    $this->configBeforeBoot = [];
    $this->refreshApplication();
});

it('builds the pinned client with the configured egress proxy, or none', function (?string $configuredProxy, ?string $expectedProxy): void {
    config()->set('outbound.http.egress_proxy', $configuredProxy);
    $this->app->forgetInstance(PinnedHttpClient::class);

    $egressProxy = (new ReflectionProperty(PinnedHttpClient::class, 'egressProxy'))->getValue($this->app->make(PinnedHttpClient::class));

    expect($egressProxy === null ? null : $egressProxy->url())->toBe($expectedProxy);
})->with([
    'unset' => [null, null],
    'empty, as an unset env variable leaves it' => ['', null],
    'configured' => ['http://proxy.internal:3128', 'http://proxy.internal:3128'],
]);

it('refuses to boot with an egress proxy that is not an http(s) proxy URL', function (mixed $configuredProxy): void {
    $this->configBeforeBoot = ['outbound.http.egress_proxy' => $configuredProxy];

    expect(fn () => $this->refreshApplication())->toThrow(InvalidArgumentException::class, 'outbound.http.egress_proxy must be an http:// or https:// proxy URL');

    $this->configBeforeBoot = [];
    $this->refreshApplication();
})->with([
    'socks' => ['socks5h://proxy.internal:1080'],
    // OUTBOUND_EGRESS_PROXY=true reaches the config as a boolean: never "no proxy".
    'a boolean' => [true],
    'an array from a published config' => [['http' => 'http://proxy.internal:3128']],
]);

it('refuses to boot with a config value of the wrong type, naming the key', function (string $key, mixed $value, string $message): void {
    $this->configBeforeBoot = [$key => $value];

    expect(fn () => $this->refreshApplication())->toThrow(InvalidArgumentException::class, $message);

    $this->configBeforeBoot = [];
    $this->refreshApplication();
})->with([
    'an integer as a string' => ['outbound.webhooks.payload_retention_days', '30', 'outbound.webhooks.payload_retention_days must be an integer.'],
    'a boolean as a string' => ['outbound.migrations.load', 'yes', 'outbound.migrations.load must be true or false.'],
    // Keys read only when a verifier, retry policy or coordinator is first built.
    'the replay tolerance' => ['outbound.webhooks.replay_tolerance_seconds', '300', 'outbound.webhooks.replay_tolerance_seconds must be an integer.'],
    'the signature cap' => ['outbound.webhooks.max_signatures', 5.0, 'outbound.webhooks.max_signatures must be an integer.'],
    'the retry jitter' => ['outbound.webhooks.retry_jitter_seconds', '5', 'outbound.webhooks.retry_jitter_seconds must be an integer.'],
    'the webhook timeout' => ['outbound.webhooks.timeout_seconds', '10', 'outbound.webhooks.timeout_seconds must be an integer.'],
    'the default concurrency' => ['outbound.webhooks.default_max_concurrency', '4', 'outbound.webhooks.default_max_concurrency must be an integer.'],
    'the response cap' => ['outbound.http.max_response_bytes', '65536', 'outbound.http.max_response_bytes must be an integer.'],
    'a whole section' => ['outbound.ssrf', 'strict', 'outbound.ssrf must be an array.'],
    'the retry preset' => ['outbound.webhooks.retry_preset', 'fast', 'outbound.webhooks.retry_preset must be standard or short.'],
    'the scope column' => ['outbound.webhooks.scope_column', 7, 'outbound.webhooks.scope_column must be a string.'],
    'an explicit null where an integer belongs' => ['outbound.http.max_response_bytes', null, 'outbound.http.max_response_bytes must be an integer.'],
    'the endpoint page URL as an array' => ['outbound.webhooks.auto_disable.endpoint_url', ['https://app.example/hooks'], 'outbound.webhooks.auto_disable.endpoint_url must be a string.'],
    'the users table as a boolean' => ['outbound.webhooks.users_table', false, 'outbound.webhooks.users_table must be a string.'],
]);

it('validates every shipped config key at boot', function (string $key, mixed $invalidValue): void {
    $this->configBeforeBoot = [$key => $invalidValue];

    expect(fn () => $this->refreshApplication())->toThrow(InvalidArgumentException::class, $key);
})->with(function (): iterable {
    $defaults = require __DIR__.'/../../config/outbound.php';

    foreach (Arr::dot(['outbound' => $defaults]) as $key => $value) {
        yield $key => [$key, is_array($value) ? false : []];
    }
});

it('rejects negative retry settings before a worker can send a delivery', function (string $key): void {
    $this->configBeforeBoot = [$key => -1];

    expect(fn () => $this->refreshApplication())->toThrow(InvalidArgumentException::class, "{$key} must not be negative.");
})->with([
    'jitter' => ['outbound.webhooks.retry_jitter_seconds'],
    'Retry-After cap' => ['outbound.webhooks.retry_after_cap_seconds'],
]);

it('allows zero jitter and a zero Retry-After cap', function (): void {
    $this->configBeforeBoot = [
        'outbound.webhooks.retry_jitter_seconds' => 0,
        'outbound.webhooks.retry_after_cap_seconds' => 0,
    ];
    $this->refreshApplication();

    expect(config('outbound.webhooks.retry_jitter_seconds'))->toBe(0)
        ->and(config('outbound.webhooks.retry_after_cap_seconds'))->toBe(0);
});

it('reads the types from the shipped schema, not from the environment', function (): void {
    // env() turns "false" into a boolean: the default must not change type with it.
    putenv('OUTBOUND_WEBHOOK_AUTO_DISABLE_ENDPOINT_URL=false');
    $this->configBeforeBoot = ['outbound.webhooks.auto_disable.endpoint_url' => 'https://app.example/hooks/{endpoint}'];

    try {
        $this->refreshApplication();

        expect(config('outbound.webhooks.auto_disable.endpoint_url'))->toBe('https://app.example/hooks/{endpoint}');
    } finally {
        putenv('OUTBOUND_WEBHOOK_AUTO_DISABLE_ENDPOINT_URL');
        $this->configBeforeBoot = [];
        $this->refreshApplication();
    }
});

it('lets products opt out of the users foreign keys with a null table', function (): void {
    $this->configBeforeBoot = ['outbound.webhooks.users_table' => null];
    $this->refreshApplication();

    expect(config('outbound.webhooks.users_table'))->toBeNull();
});

it('refuses a retry preset that is not a known name', function (mixed $preset, string $message): void {
    config()->set('outbound.webhooks.retry_preset', $preset);
    $this->app->forgetInstance(WebhookDeliveryCoordinator::class);

    expect(fn () => $this->app->make(WebhookDeliveryCoordinator::class))->toThrow(InvalidArgumentException::class, $message);
})->with([
    'not a string' => [5, 'outbound.webhooks.retry_preset must be a string.'],
    'an unknown name' => ['fast', 'outbound.webhooks.retry_preset must be standard or short.'],
]);

it('uses the package default for a key a published config lacks', function (): void {
    config()->set('outbound.webhooks', Arr::except(config('outbound.webhooks'), 'max_secrets'));
    $this->app->forgetInstance(StandardWebhookSigner::class);
    $secrets = array_map(fn (): WebhookSecret => WebhookSecret::generate(), range(1, 5));

    expect(fn () => $this->app->make(StandardWebhookSigner::class)->sign('msg_1', 1_700_000_000, '{}', $secrets))
        ->toThrow(WebhookException::class, 'Too many webhook secrets.')
        ->and($this->app->make(StandardWebhookSigner::class)->sign('msg_1', 1_700_000_000, '{}', array_slice($secrets, 0, 4))->headers['webhook-signature'])->toContain('v1,');
});

it('gives the guard the metadata policy a product binds', function (): void {
    $this->app->instance(MetadataPolicyContract::class, new class implements MetadataPolicyContract
    {
        public function additionalMetadataHosts(): array
        {
            return ['meta.example'];
        }
    });
    $this->app->forgetInstance(RemoteUrlGuard::class);

    $result = $this->app->make(RemoteUrlGuard::class)->tryAuthorize('https://meta.example/latest');

    expect($result['ok'] ? null : $result['reason'])->toBe('Host is not allowed.');
});

it('uses outbound policies registered during product boot', function (): void {
    $this->configBeforeBoot = ['outbound.ssrf.allow_private_hosts' => true];
    $this->refreshApplication();
    $this->app->register(new class($this->app) extends ServiceProvider
    {
        public function boot(): void
        {
            $this->app->instance(HostResolverContract::class, new FakeHostResolver(answers: [
                'protected.example.test' => ['10.0.0.21'],
                'public.example.test' => ['93.184.216.34'],
            ]));
            $this->app->instance(MetadataPolicyContract::class, new class implements MetadataPolicyContract
            {
                public function additionalMetadataHosts(): array
                {
                    return ['10.0.0.21'];
                }
            });
        }
    });

    $guard = $this->app->make(RemoteUrlGuard::class);
    expect($guard->tryAuthorize('https://10.0.0.21/')['ok'])->toBeFalse()
        ->and($guard->authorize('https://public.example.test/')->pinnedAddress)->toBe('93.184.216.34')
        ->and($guard->tryAuthorize('https://protected.example.test/')['ok'])->toBeFalse();
});

it('rejects invalid outbound numeric configuration at boot', function (string $key, int $value): void {
    $this->configBeforeBoot = [$key => $value];

    expect(fn () => $this->refreshApplication())->toThrow(InvalidArgumentException::class, $key);
})->with([
    ['outbound.http.timeout_seconds', 0],
    ['outbound.http.timeout_seconds', 61],
    ['outbound.http.connect_timeout_seconds', 0],
    ['outbound.http.connect_timeout_seconds', 31],
    ['outbound.http.total_deadline_seconds', 0],
    ['outbound.http.max_timeout_seconds', 0],
    ['outbound.http.max_connect_timeout_seconds', 0],
    ['outbound.http.max_response_bytes', -1],
    ['outbound.webhooks.timeout_seconds', 0],
    ['outbound.webhooks.timeout_seconds', 61],
    ['outbound.webhooks.max_payload_bytes', 0],
    ['outbound.webhooks.max_signatures', 0],
    ['outbound.webhooks.default_max_concurrency', -1],
    ['outbound.webhooks.secret_rotation_grace_seconds', -1],
]);

it('registers the automatic disable notice listener and a default recipient binding', function (): void {
    $listeners = array_map(
        static fn (mixed $listener): string => is_string($listener) ? $listener : '',
        app('events')->getRawListeners()[WebhookEndpointDisabledEvent::class] ?? [],
    );

    expect($listeners)->toContain(NotifyWebhookEndpointOwnerListener::class)
        ->and($this->app->bound(WebhookEndpointNoticeRecipientsContract::class))->toBeTrue();
});

it('refuses retired published webhook settings before applying new defaults', function (string $key, mixed $value): void {
    $this->configBeforeBoot = [$key => $value];
    expect(fn () => $this->refreshApplication())->toThrow(InvalidArgumentException::class, "{$key} was removed.");
    $this->configBeforeBoot = [];
    $this->refreshApplication();
})->with([
    ['outbound.webhooks.auto_disable.enabled', false],
    ['outbound.webhooks.auto_disable.no_success_days', 10],
    ['outbound.webhooks.auto_disable.min_consecutive_failures', 20],
    ['outbound.webhooks.auto_disable.notify_owner', null],
    ['outbound.webhooks.respect_retry_after', true],
]);

it('refuses retired environment variables even when their value is empty or the old default', function (string $key, string $value): void {
    putenv("{$key}={$value}");

    try {
        expect(fn () => $this->refreshApplication())->toThrow(InvalidArgumentException::class, "{$key} was removed.");
    } finally {
        putenv($key);
        $this->refreshApplication();
    }
})->with([
    ['OUTBOUND_WEBHOOK_AUTO_DISABLE', 'false'],
    ['OUTBOUND_WEBHOOK_AUTO_DISABLE_NO_SUCCESS_DAYS', '5'],
    ['OUTBOUND_WEBHOOK_AUTO_DISABLE_MIN_CONSECUTIVE_FAILURES', '10'],
    ['OUTBOUND_WEBHOOK_AUTO_DISABLE_NOTIFY_OWNER', ''],
    ['OUTBOUND_WEBHOOK_RESPECT_RETRY_AFTER', 'null'],
    ['OUTBOUND_WEBHOOK_RETRY_PRESET', 'standard'],
    ['OUTBOUND_WEBHOOK_RETRY_JITTER', '30'],
    ['OUTBOUND_WEBHOOK_TIMEOUT_SECONDS', '15'],
    ['OUTBOUND_WEBHOOK_DEFAULT_MAX_CONCURRENCY', '2'],
]);

it('writes the shipped default of every key an older published config lacks into the config, so config:cache keeps it', function (): void {
    $publishedBeforeTheKey = Arr::except(require __DIR__.'/../../config/outbound.php', 'webhooks.schedule');
    $this->configBeforeBoot = ['outbound' => Arr::except($publishedBeforeTheKey, ['webhooks.schedule'])];
    $this->refreshApplication();

    expect(config()->has('outbound.webhooks.schedule'))->toBeTrue()
        ->and(config('outbound.webhooks.schedule'))->toBeTrue();

    $this->configBeforeBoot = [];
    $this->refreshApplication();
});

it('refuses a malformed boolean or integer variable instead of casting it', function (string $variable, string $value, string $message): void {
    putenv("{$variable}={$value}");

    try {
        expect(fn () => $this->refreshApplication())->toThrow(InvalidArgumentException::class, $message);
    } finally {
        putenv($variable);
        $this->refreshApplication();
    }
})->with([
    // A cast would read this typo as true and open private hosts.
    'a boolean typo' => ['OUTBOUND_ALLOW_PRIVATE_HOSTS', 'flase', 'outbound.ssrf.allow_private_hosts must be true or false.'],
    'the legacy encryption switch' => ['OUTBOUND_ACCEPT_LEGACY_ENCRYPTION', 'flase', 'outbound.encryption.should_accept_legacy must be true or false.'],
    'an integer in words' => ['OUTBOUND_TIMEOUT_SECONDS', 'ten', 'outbound.http.timeout_seconds must be an integer.'],
    'a boolean as an integer' => ['OUTBOUND_TIMEOUT_SECONDS', 'true', 'outbound.http.timeout_seconds must be an integer.'],
    'null as a boolean' => ['OUTBOUND_HTTPS_ONLY', 'null', 'outbound.ssrf.https_only must be true or false.'],
    'an empty boolean' => ['OUTBOUND_HTTPS_ONLY', '', 'outbound.ssrf.https_only must be true or false.'],
    'a zero-padded integer' => ['OUTBOUND_TIMEOUT_SECONDS', '030', 'outbound.http.timeout_seconds must be an integer.'],
]);

it('does not register the deprecated delivery status alias', function (): void {
    expect(class_exists('Qiick\\Outbound\\Delivery\\DeliveryStatus', false))->toBeFalse();
});

it('validates the webhook replay tolerance at boot', function (int $seconds, bool $isAllowed): void {
    putenv("OUTBOUND_WEBHOOK_TOLERANCE_SECONDS={$seconds}");

    try {
        if ($isAllowed) {
            $this->refreshApplication();
            expect(config('outbound.webhooks.replay_tolerance_seconds'))->toBe($seconds);
            $secret = WebhookSecret::generate();
            $now = CarbonImmutable::parse('2026-12-01 10:00:00', 'UTC');
            $timestamp = $now->getTimestamp() - $seconds;
            $signedWebhook = $this->app->make(StandardWebhookSigner::class)->sign('msg_tolerance', $timestamp, '{}', [$secret]);
            $verifier = $this->app->make(StandardWebhookVerifier::class);
            $verify = static fn (CarbonImmutable $receivedAt): WebhookIdClaim => $verifier->verify(
                '{}', 'msg_tolerance', (string) $timestamp, $signedWebhook->headers['webhook-signature'], [$secret], $receivedAt, 'tolerance-test',
            );

            expect(fn () => $verify($now->addSecond()))->toThrow(WebhookException::class, 'outside the replay tolerance window')
                ->and($verify($now))->toBeInstanceOf(WebhookIdClaim::class);
        } else {
            expect(fn () => $this->refreshApplication())->toThrow(
                InvalidArgumentException::class, 'OUTBOUND_WEBHOOK_TOLERANCE_SECONDS) must be between 1 and 3600 seconds.',
            );
        }
    } finally {
        putenv('OUTBOUND_WEBHOOK_TOLERANCE_SECONDS');
        $this->refreshApplication();
    }
})->with([
    'zero seconds' => [0, false],
    'minimum' => [1, true],
    'maximum' => [3600, true],
    'above the maximum' => [3601, false],
]);

it('accepts the smallest limits and a timeout equal to its ceiling', function (): void {
    $this->configBeforeBoot = [
        'outbound.http' => [
            'max_timeout_seconds' => 1, 'max_connect_timeout_seconds' => 1, 'total_deadline_seconds' => 1,
            'timeout_seconds' => 1, 'connect_timeout_seconds' => 1,
        ],
        'outbound.webhooks' => ['timeout_seconds' => 1, 'max_payload_bytes' => 1, 'max_signatures' => 1],
    ];
    $this->refreshApplication();
    $limits = $this->app->make(OutboundHttpLimits::class);

    expect($limits->maxTimeoutSeconds)->toBe(1)
        ->and($limits->maxConnectTimeoutSeconds)->toBe(1)
        ->and($limits->totalDeadlineSeconds)->toBe(1)
        ->and($this->app->make(OutboundHttpLimits::class))->toBe($limits);
});

it('offers its config to other providers before any provider boots', function (): void {
    config()->set('outbound', []);

    (new OutboundServiceProvider($this->app))->register();

    expect(config('outbound'))->toBe(require dirname(__DIR__, 2).'/config/outbound.php');
});
