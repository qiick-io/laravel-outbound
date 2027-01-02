<?php

declare(strict_types=1);

namespace Qiick\Outbound\Laravel;

use Closure;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Events\Dispatcher as EventDispatcher;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\Env;
use Illuminate\Support\ServiceProvider;
use InvalidArgumentException;
use Qiick\Outbound\Console\Commands\CheckOutboundCommand;
use Qiick\Outbound\Console\Commands\PruneWebhookDeliveriesCommand;
use Qiick\Outbound\Console\Commands\ReencryptOutboundCommand;
use Qiick\Outbound\Console\Commands\WorkWebhookDeliveriesCommand;
use Qiick\Outbound\Contracts\HostResolverContract;
use Qiick\Outbound\Contracts\MetadataPolicyContract;
use Qiick\Outbound\Contracts\SeenWebhookIdStoreContract;
use Qiick\Outbound\Contracts\UserPublicIdResolverContract;
use Qiick\Outbound\Contracts\WebhookEndpointDisableSettingsContract;
use Qiick\Outbound\Contracts\WebhookEndpointNoticeRecipientsContract;
use Qiick\Outbound\Contracts\WebhookSecretResolverContract;
use Qiick\Outbound\Data\CollectionPageSizeData;
use Qiick\Outbound\Delivery\DatabaseDeliveryStore;
use Qiick\Outbound\Delivery\DatabaseUserPublicIdResolver;
use Qiick\Outbound\Delivery\EndpointDisablePolicy;
use Qiick\Outbound\Delivery\WebhookDeliveryCoordinator;
use Qiick\Outbound\Delivery\WebhookEndpointDisableSettingsData;
use Qiick\Outbound\Enums\WebhookRetryPresetEnum;
use Qiick\Outbound\Events\WebhookEndpointDisabledEvent;
use Qiick\Outbound\Http\EgressProxy;
use Qiick\Outbound\Http\HttpRequestOptions;
use Qiick\Outbound\Http\OutboundHttpLimits;
use Qiick\Outbound\Http\PinnedHttpClient;
use Qiick\Outbound\Listeners\NotifyWebhookEndpointOwnerListener;
use Qiick\Outbound\Models\WebhookEndpoint;
use Qiick\Outbound\Retry\RetryPolicy;
use Qiick\Outbound\Retry\SystemRandomizer;
use Qiick\Outbound\Ssrf\AuthorizedDestination;
use Qiick\Outbound\Ssrf\DnsHostResolver;
use Qiick\Outbound\Ssrf\RemoteUrlGuard;
use Qiick\Outbound\Webhooks\CacheSeenWebhookIdStore;
use Qiick\Outbound\Webhooks\DatabaseWebhookSecretResolver;
use Qiick\Outbound\Webhooks\EndpointCreatorRecipients;
use Qiick\Outbound\Webhooks\SecretRotator;
use Qiick\Outbound\Webhooks\SignedWebhook;
use Qiick\Outbound\Webhooks\StandardWebhookSigner;
use Qiick\Outbound\Webhooks\StandardWebhookVerifier;
use Qiick\Outbound\Webhooks\WebhookException;
use Qiick\Outbound\Webhooks\WebhookIdClaim;
use ReflectionFunction;
use Symfony\Component\VarDumper\Cloner\AbstractCloner;
use Symfony\Component\VarDumper\VarDumper;

/**
 * Auto-discovered Laravel service provider for qiick/laravel-outbound.
 *
 * @api
 */
final class OutboundServiceProvider extends ServiceProvider
{
    private const int MIN_WEBHOOK_REPLAY_TOLERANCE_SECONDS = 1;

    private const int MAX_WEBHOOK_REPLAY_TOLERANCE_SECONDS = 3_600;

    /** @var array<mixed>|null */
    private ?array $defaults = null;

    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../../config/outbound.php', 'outbound');

        $this->app->singleton(CollectionPageSizeData::class, static fn (): CollectionPageSizeData => new CollectionPageSizeData);

        $this->registerDumpCasters();
        $this->registerHttpStack();
        $this->registerWebhookVerification();
        $this->registerDeliveryWorkers();
    }

    /**
     * Symfony inspects public properties even when the object supplies
     * __debugInfo(). These stateless casters replace the raw properties with
     * the same projection used by native dumps.
     */
    private function registerDumpCasters(): void
    {
        if (! class_exists(AbstractCloner::class)) {
            return;
        }

        $casters = array_fill_keys(
            [HttpRequestOptions::class, AuthorizedDestination::class, SignedWebhook::class, WebhookIdClaim::class],
            static fn (#[\SensitiveParameter] HttpRequestOptions|AuthorizedDestination|SignedWebhook|WebhookIdClaim $holder): array => $holder->__debugInfo(),
        );
        AbstractCloner::$defaultCasters = array_replace(AbstractCloner::$defaultCasters, $casters);

        // Laravel may have created its dump handler before this provider ran.
        // Add the casters to any captured cloner and keep the original handler.
        $handler = VarDumper::setHandler(null);
        VarDumper::setHandler($handler);

        if ($handler instanceof Closure) {
            foreach ((new ReflectionFunction($handler))->getClosureUsedVariables() as $capturedValue) {
                if ($capturedValue instanceof AbstractCloner) {
                    $capturedValue->addCasters($casters);
                }
            }
        }
    }

    /**
     * The SSRF guard and the pinned client that every outbound request (webhook
     * or otherwise) goes through. The Factory is private so a product's global
     * Http options cannot replace the curl wrap.
     */
    private function registerHttpStack(): void
    {
        $this->app->singleton(HostResolverContract::class, DnsHostResolver::class);

        $this->app->singleton(RemoteUrlGuard::class, function (Application $app): RemoteUrlGuard {
            $resolver = $app->make(HostResolverContract::class);
            $config = $app->make(ConfigRepository::class);

            return new RemoteUrlGuard(
                hostResolver: $resolver,
                allowPrivateHosts: $this->configBool($config, 'outbound.ssrf.allow_private_hosts'),
                httpsOnly: $this->configBool($config, 'outbound.ssrf.https_only'),
                metadataPolicy: $app->bound(MetadataPolicyContract::class) ? $app->make(MetadataPolicyContract::class) : null,
            );
        });

        $this->app->singleton(OutboundHttpLimits::class, function (Application $app): OutboundHttpLimits {
            $config = $app->make(ConfigRepository::class);

            return new OutboundHttpLimits(
                maxTimeoutSeconds: $this->configInt($config, 'outbound.http.max_timeout_seconds'),
                maxConnectTimeoutSeconds: $this->configInt($config, 'outbound.http.max_connect_timeout_seconds'),
                totalDeadlineSeconds: $this->configInt($config, 'outbound.http.total_deadline_seconds'),
                maxResponseBytes: $this->configInt($config, 'outbound.http.max_response_bytes'),
            );
        });

        $this->app->singleton(PinnedHttpClient::class, function (Application $app): PinnedHttpClient {
            $config = $app->make(ConfigRepository::class);

            return new PinnedHttpClient(
                new HttpFactory,
                $app->make(RemoteUrlGuard::class),
                $app->make(OutboundHttpLimits::class),
                egressProxy: $this->configuredEgressProxy($config),
                events: $app->make(EventDispatcher::class),
                defaultOptions: new HttpRequestOptions(
                    timeoutSeconds: $this->configInt($config, 'outbound.http.timeout_seconds'),
                    connectTimeoutSeconds: $this->configInt($config, 'outbound.http.connect_timeout_seconds'),
                    maxResponseBytes: $this->configInt($config, 'outbound.http.max_response_bytes'),
                ),
            );
        });
    }

    /**
     * Signing, verification, deduplication and secret rotation. The dedupe
     * store refuses a process-local cache outside tests: a replay on another
     * worker would otherwise pass verification.
     */
    private function registerWebhookVerification(): void
    {
        $this->app->singleton(SeenWebhookIdStoreContract::class, function (Application $app): SeenWebhookIdStoreContract {
            // ArrayStore is atomic but process-local — allow only in the testing env.
            return new CacheSeenWebhookIdStore(
                $app->make(CacheRepository::class),
                allowArrayStore: $app->environment('testing'),
            );
        });

        $this->app->singleton(StandardWebhookSigner::class, function (Application $app): StandardWebhookSigner {
            $config = $app->make(ConfigRepository::class);

            return new StandardWebhookSigner(
                maxPayloadBytes: $this->configInt($config, 'outbound.webhooks.max_payload_bytes'),
                maxSecrets: $this->configInt($config, 'outbound.webhooks.max_secrets'),
                events: $app->make(EventDispatcher::class),
            );
        });

        $this->app->singleton(StandardWebhookVerifier::class, function (Application $app): StandardWebhookVerifier {
            $config = $app->make(ConfigRepository::class);

            return new StandardWebhookVerifier(
                replayToleranceSeconds: $this->webhookReplayToleranceSeconds($config),
                maxPayloadBytes: $this->configInt($config, 'outbound.webhooks.max_payload_bytes'),
                maxSignatures: $this->configInt($config, 'outbound.webhooks.max_signatures'),
                maxSecrets: $this->configInt($config, 'outbound.webhooks.max_secrets'),
                seenIds: $app->make(SeenWebhookIdStoreContract::class),
            );
        });

        $this->app->singleton(WebhookSecretResolverContract::class, DatabaseWebhookSecretResolver::class);

        $this->app->singleton(SecretRotator::class, function (Application $app): SecretRotator {
            $config = $app->make(ConfigRepository::class);

            return new SecretRotator(
                maxSecrets: $this->configInt($config, 'outbound.webhooks.max_secrets'),
                defaultGraceSeconds: $this->configInt($config, 'outbound.webhooks.secret_rotation_grace_seconds'),
            );
        });
    }

    /**
     * Persistence, retry scheduling and the coordinator the worker calls.
     * Every configured value is read through the typed helpers so a wrong type
     * stops the boot instead of the first delivery.
     */
    private function registerDeliveryWorkers(): void
    {
        $this->app->singleton(DatabaseDeliveryStore::class, function (Application $app): DatabaseDeliveryStore {
            $config = $app->make(ConfigRepository::class);
            $scopeColumn = $config->get('outbound.webhooks.scope_column');

            if ($scopeColumn !== null && ! is_string($scopeColumn)) {
                throw new InvalidArgumentException('outbound.webhooks.scope_column must be a string.');
            }

            return new DatabaseDeliveryStore(
                scopeColumn: $scopeColumn !== null && $scopeColumn !== '' ? $scopeColumn : null,
                payloadRetentionDays: $this->configInt($config, 'outbound.webhooks.payload_retention_days'),
                deliveryRetentionDays: $this->configInt($config, 'outbound.webhooks.delivery_retention_days'),
                maxAttempts: $this->configInt($config, 'outbound.webhooks.max_attempts'),
                maxConcurrency: $this->configInt($config, 'outbound.webhooks.max_concurrency'),
                collectionPageSize: $app->make(CollectionPageSizeData::class),
            );
        });

        $this->app->singleton(RetryPolicy::class, function (Application $app): RetryPolicy {
            $config = $app->make(ConfigRepository::class);

            return new RetryPolicy(
                new SystemRandomizer,
                jitterSeconds: $this->configInt($config, 'outbound.webhooks.retry_jitter_seconds'),
                retryAfterCapSeconds: $this->configInt($config, 'outbound.webhooks.retry_after_cap_seconds'),
            );
        });

        $this->app->singleton(EndpointDisablePolicy::class, static fn (Application $app): EndpointDisablePolicy => new EndpointDisablePolicy(
            // Resolve scoped product bindings per decision, including in long-lived workers.
            static fn (WebhookEndpoint $endpoint): ?WebhookEndpointDisableSettingsData => $app->bound(WebhookEndpointDisableSettingsContract::class)
                ? $app->make(WebhookEndpointDisableSettingsContract::class)->settingsFor($endpoint)
                : null,
        ));

        $this->app->singleton(UserPublicIdResolverContract::class, DatabaseUserPublicIdResolver::class);

        $this->app->singleton(WebhookDeliveryCoordinator::class, function (Application $app): WebhookDeliveryCoordinator {
            $config = $app->make(ConfigRepository::class);

            return new WebhookDeliveryCoordinator(
                $app->make(DatabaseDeliveryStore::class),
                $app->make(WebhookSecretResolverContract::class),
                $app->make(StandardWebhookSigner::class),
                $app->make(PinnedHttpClient::class),
                $app->make(RetryPolicy::class),
                $app->make(OutboundHttpLimits::class),
                timeoutSeconds: $this->configInt($config, 'outbound.webhooks.timeout_seconds'),
                connectTimeoutSeconds: $this->configInt($config, 'outbound.http.connect_timeout_seconds'),
                defaultRetryPreset: $this->defaultRetryPreset($config),
                defaultMaxConcurrency: $this->configInt($config, 'outbound.webhooks.default_max_concurrency'),
                maxResponseBytes: $this->configInt($config, 'outbound.http.max_response_bytes'),
                exceptionHandler: $app->make(ExceptionHandler::class),
                disablePolicy: $app->make(EndpointDisablePolicy::class),
                events: $app->make(EventDispatcher::class),
                userPublicIdResolver: $app->make(UserPublicIdResolverContract::class),
            );
        });
    }

    /**
     * The webhook tables are mandatory, so the package loads its own
     * migrations unless `outbound.migrations.load` is off; a product that
     * turns it off publishes them instead, so every product runs the same
     * schema.
     *
     * Every `outbound.*` value is read once here, so a value of the wrong
     * type stops the boot naming its key (fleet convention F1) instead of
     * failing at the first delivery or verification.
     *
     * @throws WebhookException when `outbound.webhooks.max_secrets` is outside
     *                          1–4: the fixed limit is refused at boot, not at
     *                          the first rotation
     * @throws InvalidArgumentException when a value has the wrong type or range
     */
    public function boot(): void
    {
        $config = $this->app->make(ConfigRepository::class);

        // mergeConfigFrom() merges the top level only: a key an older
        // published config lacks gets its shipped default here, so
        // `config:cache` (which boots the providers) stores the merged result.
        if (! $this->app->configurationIsCached()) {
            $config->set('outbound', array_replace_recursive($this->packageDefaults(), (array) $config->get('outbound', [])));
        }

        $this->assertNoRetiredWebhookSettings($config);

        $this->app->make(SecretRotator::class);
        $this->app->make(DatabaseDeliveryStore::class);
        // Validate the proxy without resolving the client or guard. A product
        // provider may bind the resolver and metadata policy later in boot.
        $this->configuredEgressProxy($config);
        // The other services are built on first use, after a test or a
        // product has changed the config or a binding; their values are
        // checked here against their shipped types and security limits.
        $this->assertConfigTypes($config);
        $this->webhookReplayToleranceSeconds($config);
        $this->assertNumericRanges($config);

        // A disabled published default is harmless. Active settings must
        // be removed explicitly so a deployment cannot silently lose its format.
        foreach (['outbound.webhooks.allow_raw_legacy_secret' => false, 'outbound.webhooks.legacy_profiles' => []] as $removedKey => $disabledValue) {
            if ($config->get($removedKey, $disabledValue) !== $disabledValue) {
                throw new InvalidArgumentException("{$removedKey} was removed. Remove it from your published config and use Standard Webhooks.");
            }
        }

        $this->defaultRetryPreset($config);

        $this->app->bindIf(WebhookEndpointNoticeRecipientsContract::class, EndpointCreatorRecipients::class);
        $this->app->make(EventDispatcher::class)->listen(WebhookEndpointDisabledEvent::class, NotifyWebhookEndpointOwnerListener::class);

        if ($this->configBool($config, 'outbound.webhooks.schedule')) {
            $this->callAfterResolving(Schedule::class, static function (Schedule $schedule): void {
                $schedule->command('outbound:prune-deliveries')
                    ->name(CheckOutboundCommand::PACKAGE_PRUNE_SCHEDULE)
                    ->daily()->onOneServer()->withoutOverlapping();
            });
        }

        $migrationsPath = __DIR__.'/../../database/migrations';

        if ($this->configBool($config, 'outbound.migrations.load')) {
            $this->loadMigrationsFrom($migrationsPath);
        }

        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__.'/../../config/outbound.php' => config_path('outbound.php'),
            ], 'outbound-config');

            $this->publishesMigrations([$migrationsPath => database_path('migrations')], 'outbound-migrations');

            $this->commands([WorkWebhookDeliveriesCommand::class, PruneWebhookDeliveriesCommand::class, CheckOutboundCommand::class, ReencryptOutboundCommand::class]);
        }
    }

    /**
     * Shipped types are fixed independently of environment values, so a typo
     * can never redefine the type of a configuration key.
     *
     * @return iterable<string, 'int'|'bool'|'string'|'?string'>
     */
    private static function configTypes(): iterable
    {
        yield 'outbound.migrations.load' => 'bool';
        yield 'outbound.encryption.previous_keys' => '?string';
        yield 'outbound.encryption.should_accept_legacy' => 'bool';
        yield 'outbound.ssrf.allow_private_hosts' => 'bool';
        yield 'outbound.ssrf.https_only' => 'bool';
        yield 'outbound.http.timeout_seconds' => 'int';
        yield 'outbound.http.connect_timeout_seconds' => 'int';
        yield 'outbound.http.max_timeout_seconds' => 'int';
        yield 'outbound.http.max_connect_timeout_seconds' => 'int';
        yield 'outbound.http.total_deadline_seconds' => 'int';
        yield 'outbound.http.max_response_bytes' => 'int';
        yield 'outbound.http.egress_proxy' => '?string';
        yield 'outbound.webhooks.replay_tolerance_seconds' => 'int';
        yield 'outbound.webhooks.max_payload_bytes' => 'int';
        yield 'outbound.webhooks.max_signatures' => 'int';
        yield 'outbound.webhooks.max_secrets' => 'int';
        yield 'outbound.webhooks.secret_rotation_grace_seconds' => 'int';
        yield 'outbound.webhooks.retry_preset' => 'string';
        yield 'outbound.webhooks.retry_jitter_seconds' => 'int';
        yield 'outbound.webhooks.timeout_seconds' => 'int';
        yield 'outbound.webhooks.retry_after_cap_seconds' => 'int';
        yield 'outbound.webhooks.default_max_concurrency' => 'int';
        yield 'outbound.webhooks.max_attempts' => 'int';
        yield 'outbound.webhooks.max_concurrency' => 'int';
        yield 'outbound.webhooks.payload_retention_days' => 'int';
        yield 'outbound.webhooks.delivery_retention_days' => 'int';
        yield 'outbound.webhooks.schedule' => 'bool';
        yield 'outbound.webhooks.auto_disable.endpoint_url' => '?string';
        yield 'outbound.webhooks.scope_column' => '?string';
        yield 'outbound.webhooks.users_table' => '?string';
    }

    /**
     * Checks every configured value against its shipped type, and every section
     * (`outbound.webhooks`, …) against an array, so a section replaced by a
     * scalar is not read as "every key missing".
     *
     * @throws InvalidArgumentException naming the first key of the wrong type
     */
    private function assertConfigTypes(ConfigRepository $config): void
    {
        foreach (self::configTypes() as $key => $type) {
            for ($section = dirname(str_replace('.', '/', $key)); $section !== 'outbound'; $section = dirname($section)) {
                $sectionKey = str_replace('/', '.', $section);

                if ($config->has($sectionKey) && ! is_array($config->get($sectionKey))) {
                    throw new InvalidArgumentException("{$sectionKey} must be an array.");
                }
            }

            match ($type) {
                'int' => $this->configInt($config, $key),
                'bool' => $this->configBool($config, $key),
                'string' => $this->configString($config, $key),
                '?string' => $this->configValue($config, $key) === null ? null : $this->configString($config, $key),
            };
        }
    }

    /**
     * Reject unusable defaults before a worker can send or record a delivery.
     */
    private function assertNumericRanges(ConfigRepository $config): void
    {
        $timeoutCeilingKey = 'outbound.http.max_timeout_seconds';
        $connectTimeoutCeilingKey = 'outbound.http.max_connect_timeout_seconds';

        foreach ([
            $timeoutCeilingKey, $connectTimeoutCeilingKey, 'outbound.http.total_deadline_seconds',
            'outbound.webhooks.max_payload_bytes', 'outbound.webhooks.max_signatures',
        ] as $key) {
            if ($this->configInt($config, $key) < 1) {
                throw new InvalidArgumentException("{$key} must be at least 1.");
            }
        }

        foreach ([
            'outbound.http.timeout_seconds' => $timeoutCeilingKey,
            'outbound.http.connect_timeout_seconds' => $connectTimeoutCeilingKey,
            'outbound.webhooks.timeout_seconds' => $timeoutCeilingKey,
        ] as $key => $ceilingKey) {
            $value = $this->configInt($config, $key);
            $maximum = $this->configInt($config, $ceilingKey);

            if ($value < 1 || $value > $maximum) {
                throw new InvalidArgumentException("{$key} must be between 1 and {$maximum}.");
            }
        }

        foreach ([
            'outbound.http.max_response_bytes', 'outbound.webhooks.default_max_concurrency',
            'outbound.webhooks.secret_rotation_grace_seconds', 'outbound.webhooks.retry_jitter_seconds',
            'outbound.webhooks.retry_after_cap_seconds',
        ] as $key) {
            if ($this->configInt($config, $key) < 0) {
                throw new InvalidArgumentException("{$key} must not be negative.");
            }
        }
    }

    /**
     * Only null and an empty environment value disable the dedicated proxy.
     */
    private function configuredEgressProxy(ConfigRepository $config): ?EgressProxy
    {
        $proxy = $config->get('outbound.http.egress_proxy');

        return $proxy === null || $proxy === '' ? null : EgressProxy::fromUrl(is_string($proxy) ? $proxy : '');
    }

    /**
     * Refuse old inputs before a worker can change an endpoint or send mail
     * under defaults the operator previously overrode.
     */
    private function assertNoRetiredWebhookSettings(ConfigRepository $config): void
    {
        $environmentKeys = [
            'OUTBOUND_WEBHOOK_AUTO_DISABLE',
            'OUTBOUND_WEBHOOK_AUTO_DISABLE_NO_SUCCESS_DAYS',
            'OUTBOUND_WEBHOOK_AUTO_DISABLE_MIN_CONSECUTIVE_FAILURES',
            'OUTBOUND_WEBHOOK_AUTO_DISABLE_NOTIFY_OWNER',
            'OUTBOUND_WEBHOOK_RESPECT_RETRY_AFTER',
            'OUTBOUND_WEBHOOK_RETRY_PRESET',
            'OUTBOUND_WEBHOOK_RETRY_JITTER',
            'OUTBOUND_WEBHOOK_TIMEOUT_SECONDS',
            'OUTBOUND_WEBHOOK_DEFAULT_MAX_CONCURRENCY',
        ];

        foreach ($environmentKeys as $key) {
            if (Env::getRepository()->has($key)) {
                throw new InvalidArgumentException("{$key} was removed. Remove it from the environment and follow UPGRADING.md for webhook settings.");
            }
        }

        $configKeys = [
            'outbound.webhooks.auto_disable.enabled',
            'outbound.webhooks.auto_disable.no_success_days',
            'outbound.webhooks.auto_disable.min_consecutive_failures',
            'outbound.webhooks.auto_disable.notify_owner',
            'outbound.webhooks.respect_retry_after',
        ];

        foreach ($configKeys as $key) {
            if ($config->has($key)) {
                throw new InvalidArgumentException("{$key} was removed. Update config/outbound.php and rebuild the config cache. See UPGRADING.md for webhook settings.");
            }
        }
    }

    /**
     * Bound the time a signed message can remain eligible for verification,
     * including when the verifier has yet to be resolved.
     */
    private function webhookReplayToleranceSeconds(ConfigRepository $config): int
    {
        $seconds = $this->configInt($config, 'outbound.webhooks.replay_tolerance_seconds');

        if ($seconds < self::MIN_WEBHOOK_REPLAY_TOLERANCE_SECONDS || $seconds > self::MAX_WEBHOOK_REPLAY_TOLERANCE_SECONDS) {
            throw new InvalidArgumentException(sprintf(
                'outbound.webhooks.replay_tolerance_seconds (OUTBOUND_WEBHOOK_TOLERANCE_SECONDS) must be between %d and %d seconds.',
                self::MIN_WEBHOOK_REPLAY_TOLERANCE_SECONDS,
                self::MAX_WEBHOOK_REPLAY_TOLERANCE_SECONDS,
            ));
        }

        return $seconds;
    }

    /**
     * @throws InvalidArgumentException when the value is not a preset name
     */
    private function defaultRetryPreset(ConfigRepository $config): WebhookRetryPresetEnum
    {
        return WebhookRetryPresetEnum::tryFrom($this->configString($config, 'outbound.webhooks.retry_preset'))
            ?? throw new InvalidArgumentException('outbound.webhooks.retry_preset must be standard or short.');
    }

    /**
     * @throws InvalidArgumentException when the value is not an integer
     */
    private function configInt(ConfigRepository $config, string $key): int
    {
        $value = $this->configValue($config, $key);

        return is_int($value) ? $value : throw new InvalidArgumentException("{$key} must be an integer.");
    }

    /**
     * @throws InvalidArgumentException when the value is not a boolean
     */
    private function configBool(ConfigRepository $config, string $key): bool
    {
        $value = $this->configValue($config, $key);

        return is_bool($value) ? $value : throw new InvalidArgumentException("{$key} must be true or false.");
    }

    /**
     * @throws InvalidArgumentException when the value is not a string
     */
    private function configString(ConfigRepository $config, string $key): string
    {
        $value = $this->configValue($config, $key);

        return is_string($value) ? $value : throw new InvalidArgumentException("{$key} must be a string.");
    }

    /**
     * The configured value, or the package's own default from
     * config/outbound.php when the key is missing: Laravel merges only the
     * top level of a package config, so a config published before a key
     * existed lacks it. A value present but of the wrong type, null
     * included, stops the boot instead of silently becoming the default.
     */
    private function configValue(ConfigRepository $config, string $key): mixed
    {
        return $config->has($key) ? $config->get($key) : data_get(['outbound' => $this->packageDefaults()], $key);
    }

    /**
     * config/outbound.php as shipped, the reference for missing keys and types.
     *
     * @return array<mixed>
     */
    private function packageDefaults(): array
    {
        if ($this->defaults !== null) {
            return $this->defaults;
        }

        $defaults = require __DIR__.'/../../config/outbound.php';

        return $this->defaults = is_array($defaults) ? $defaults : [];
    }
}
