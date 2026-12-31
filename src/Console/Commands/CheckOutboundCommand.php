<?php

declare(strict_types=1);

namespace Qiick\Outbound\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Database\Schema\Builder;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Qiick\Outbound\Contracts\HostResolverContract;
use Qiick\Outbound\Contracts\UserPublicIdResolverContract;
use Qiick\Outbound\Crypto\VersionedEncryptedCast;
use Qiick\Outbound\Delivery\DatabaseDeliveryStore;
use Qiick\Outbound\Delivery\DatabaseUserPublicIdResolver;
use Qiick\Outbound\Models\WebhookDelivery;
use Qiick\Outbound\Models\WebhookDeliveryAttempt;
use Qiick\Outbound\Models\WebhookEndpoint;
use Qiick\Outbound\Models\WebhookEndpointSecret;
use Qiick\Outbound\Models\WebhookSubscription;
use Qiick\Outbound\Ssrf\DnsHostResolver;
use Qiick\Outbound\Webhooks\CacheSeenWebhookIdStore;
use Qiick\Outbound\Webhooks\UnsupportedWebhookIdCacheStoreException;
use Qiick\Outbound\Webhooks\WebhookIdClaim;
use Qiick\Outbound\Webhooks\WebhookIdStoreFailedException;
use Throwable;

/**
 * The deploy check (fleet convention F2): what the boot does not verify.
 * A config value of the wrong type already stops the boot (F1), so this
 * command running at all proves the config; it adds the webhook id dedupe
 * store (with a probe claim) and the tables. One line per problem, exit 1 on any.
 *
 * @internal
 */
final class CheckOutboundCommand extends Command
{
    public const PACKAGE_PRUNE_SCHEDULE = 'outbound:package-prune';

    /** @var string */
    protected $signature = 'outbound:check';

    /** @var string */
    protected $description = 'Check the outbound configuration and environment for a deploy';

    public function handle(Schedule $schedule): int
    {
        if (config('outbound.ssrf.https_only') === false) {
            $this->warn('WARNING OUTBOUND_HTTPS_ONLY=false allows unencrypted HTTP requests.');
        }

        if (config('outbound.ssrf.allow_private_hosts') === true) {
            $this->warn('WARNING OUTBOUND_ALLOW_PRIVATE_HOSTS=true allows requests to private-network destinations.');
        }

        $this->warnAboutMissingUserPublicId();
        $this->warnAboutUnscheduledWorker($schedule);

        // A failed database-backed cache query can abort the current
        // transaction on PostgreSQL. Inspect the schema before the probe.
        $problems = [...$this->tableProblems(), ...$this->scopeColumnProblems(), ...$this->legacyEncryptionProblems(), ...$this->scheduleProblems($schedule), ...$this->lookupHelperProblems(), ...$this->dedupeStoreProblems()];

        foreach ($problems as $problem) {
            $this->error($problem);
        }

        if ($problems !== []) {
            return self::FAILURE;
        }

        $this->info('outbound: configuration and environment are ready.');

        return self::SUCCESS;
    }

    /**
     * A warning, not a problem: Laravel's own users table has no public id,
     * and only the redelivery event's user depends on it. A product with its
     * own resolver answers for itself.
     */
    private function warnAboutMissingUserPublicId(): void
    {
        $usersTable = config('outbound.webhooks.users_table');

        if (! is_string($usersTable) || $usersTable === ''
            || ! $this->laravel->make(UserPublicIdResolverContract::class) instanceof DatabaseUserPublicIdResolver) {
            return;
        }

        $schema = Schema::connection((new WebhookDelivery)->getConnectionName());

        if ($schema->hasTable($usersTable) && ! $schema->hasColumn($usersTable, 'public_id')) {
            $this->warn("WARNING outbound.webhooks.users_table: table {$usersTable} has no public_id column, so redelivery events carry no user (triggeredBy is null). Add the column or bind UserPublicIdResolverContract.");
        }
    }

    /**
     * A warning, not a problem: a product may call the coordinator's work()
     * from a job of its own, which the schedule does not show.
     */
    private function warnAboutUnscheduledWorker(Schedule $schedule): void
    {
        foreach ($schedule->events() as $event) {
            if (str_contains((string) $event->command, 'outbound:work-deliveries')) {
                return;
            }
        }

        $this->warn('WARNING schedule: outbound:work-deliveries is not scheduled, so stored webhook deliveries are never sent. Schedule it, or ignore this if a job of your own calls WebhookDeliveryCoordinator::work().');
    }

    /**
     * Webhook sends look host names up in a child PHP process, so their
     * deadline can stop a slow lookup. Without proc_open none of them goes
     * out. A product's own resolver answers for itself.
     *
     * @return list<string>
     */
    private function lookupHelperProblems(): array
    {
        $hostResolver = $this->laravel->make(HostResolverContract::class);

        return $hostResolver instanceof DnsHostResolver && ! $hostResolver->canStartLookupHelper()
            ? ['php: proc_open is disabled, so no webhook is sent to a host name. Remove it from disable_functions for the delivery workers.']
            : [];
    }

    /** @return list<string> */
    private function scheduleProblems(Schedule $schedule): array
    {
        // The beta names are gone since 1.0.0-rc.1, so a schedule still using
        // one fails on every run: name the replacement at deploy time.
        $replacements = [
            'outbound:webhooks:work' => 'outbound:work-deliveries',
            'outbound:webhooks:prune' => 'outbound:prune-deliveries',
        ];
        $doesPackageSchedulePrune = config('outbound.webhooks.schedule') === true;
        $problems = [];

        foreach ($schedule->events() as $event) {
            if ($event->description === self::PACKAGE_PRUNE_SCHEDULE
                || $event->command === null
                || preg_match('/(?:^|\s)[\'"]?artisan[\'"]?\s+[\'"]?(outbound:webhooks:\w+|outbound:prune-deliveries)[\'"]?(?:\s|$)/', $event->command, $matches) !== 1) {
                continue;
            }

            $command = $matches[1];

            if ($doesPackageSchedulePrune && in_array($command, ['outbound:webhooks:prune', 'outbound:prune-deliveries'], true)) {
                $problems[] = "schedule: remove {$command}; the package schedules outbound:prune-deliveries.";
            } elseif (isset($replacements[$command])) {
                $problems[] = "schedule: replace {$command} with {$replacements[$command]}.";
            }
        }

        return $problems;
    }

    /**
     * The package's dedupe store refuses a cache whose `add()` is not atomic
     * across processes (ArrayStore outside tests), which would let a
     * replayed webhook through on another worker. Built over the default
     * cache as the provider builds it.
     *
     * @return list<string>
     */
    private function dedupeStoreProblems(): array
    {
        try {
            $store = new CacheSeenWebhookIdStore($this->laravel->make(CacheRepository::class), allowArrayStore: $this->laravel->environment('testing'));
        } catch (UnsupportedWebhookIdCacheStoreException $exception) {
            return ["cache.default: {$exception->getMessage()}"];
        } catch (Throwable $exception) {
            return ['cache.default: could not resolve the webhook id dedupe store ('.$exception::class.').'];
        }

        // A probe claim, given back at once: a store that cannot be reached
        // (a database store without its table, Redis down) fails here, not
        // on the first webhook.
        $probeClaim = WebhookIdClaim::generate('outbound:check', Str::uuid()->toString());

        try {
            if (! $store->claim($probeClaim, 60)) {
                return ['cache.default: the webhook id dedupe store did not record the probe claim.'];
            }

            $store->release($probeClaim);
        } catch (WebhookIdStoreFailedException $exception) {
            // The previous exception may carry a connection string: only its class is shown.
            $cause = $exception->getPrevious() === null ? $exception::class : $exception->getPrevious()::class;

            return ["cache.default: the webhook id dedupe store cannot claim an id ({$cause})."];
        }

        return [];
    }

    /**
     * @return list<string>
     */
    private function tableProblems(): array
    {
        $problems = [];

        $endpoint = new WebhookEndpoint;
        $models = [
            $endpoint,
            new WebhookEndpointSecret,
            new WebhookSubscription,
            new WebhookDelivery,
            new WebhookDeliveryAttempt,
        ];

        foreach ($models as $model) {
            $schema = Schema::connection($model->getConnectionName());

            if (! $schema->hasTable($model->getTable())) {
                $problems[] = "database: table {$model->getTable()} is missing (run the migrations).";

                continue;
            }

            array_push($problems, ...$this->schemaDriftProblems($model->getTable(), $schema));
        }

        if (! Schema::connection($endpoint->getConnectionName())->hasTable(VersionedEncryptedCast::CONVERSIONS_TABLE)) {
            $problems[] = 'database: table '.VersionedEncryptedCast::CONVERSIONS_TABLE.' is missing (run the migrations).';
        }

        $usersTable = $this->laravel->make('config')->get('outbound.webhooks.users_table');

        // Null or empty: the migrations create no users foreign keys.
        if (is_string($usersTable) && $usersTable !== '' && ! Schema::connection($endpoint->getConnectionName())->hasTable($usersTable)) {
            $problems[] = "outbound.webhooks.users_table: table {$usersTable} is missing.";
        }

        return $problems;
    }

    /**
     * A wrong scope column would otherwise show only at the first scoped
     * dispatch. The check cannot see which scope the product passes, so for a
     * numeric column it says what dispatch() accepts.
     *
     * @return list<string>
     */
    private function scopeColumnProblems(): array
    {
        $scopeColumn = config('outbound.webhooks.scope_column');
        $endpoint = new WebhookEndpoint;
        $schema = Schema::connection($endpoint->getConnectionName());

        if (! is_string($scopeColumn) || $scopeColumn === '' || ! $schema->hasTable($endpoint->getTable())) {
            return [];
        }

        if (! $schema->hasColumn($endpoint->getTable(), $scopeColumn)) {
            return ["outbound.webhooks.scope_column: column {$endpoint->getTable()}.{$scopeColumn} is missing."];
        }

        if (DatabaseDeliveryStore::isNumericEndpointColumn($scopeColumn)) {
            $this->info("outbound.webhooks.scope_column: {$endpoint->getTable()}.{$scopeColumn} is numeric, so dispatch() takes an integer scope, never a public id.");
        }

        return [];
    }

    /**
     * Rows from before the current envelope cannot be read until
     * `outbound:reencrypt` has run, so their deliveries would fail. The upgrade
     * switch that lets it read them is a warning only while there are any: left
     * on after that, it would accept values moved into these columns. Once the
     * conversion is recorded the switch does nothing and legacy rows are a problem.
     *
     * @return list<string>
     */
    private function legacyEncryptionProblems(): array
    {
        $legacyColumns = [];

        foreach ([[new WebhookEndpointSecret, 'secret'], [new WebhookEndpoint, 'headers'], [new WebhookDelivery, 'payload']] as [$model, $column]) {
            $table = $model->getTable();

            if (Schema::connection($model->getConnectionName())->hasColumn($table, $column)
                && $model->getConnection()->table($table)->whereNotNull($column)->where($column, 'not like', VersionedEncryptedCast::FORMAT_VERSION.':%')->exists()) {
                $legacyColumns[] = "{$table}.{$column}";
            }
        }

        $isConversionOpen = VersionedEncryptedCast::isConversionOpen((new WebhookEndpoint)->getConnection());
        $refusedRowProblems = array_map(static fn (string $column): string => "database: {$column} holds rows in a legacy encryption format, which are refused; see UPGRADING.md#encrypted-columns.", $legacyColumns);

        if (config('outbound.encryption.should_accept_legacy') !== true) {
            if ($isConversionOpen && $legacyColumns === []) {
                $this->warn('WARNING database: no legacy encrypted rows are left, but the conversion is not recorded as complete. Run outbound:reencrypt once.');
            }

            return $refusedRowProblems;
        }

        if ($legacyColumns === []) {
            return ['outbound.encryption.should_accept_legacy: no legacy rows are left; remove OUTBOUND_ACCEPT_LEGACY_ENCRYPTION and rebuild the configuration cache.'];
        }

        if (! $isConversionOpen) {
            return [...$refusedRowProblems, 'outbound.encryption.should_accept_legacy: has no effect once '.VersionedEncryptedCast::CONVERSIONS_TABLE.' records the conversion; remove OUTBOUND_ACCEPT_LEGACY_ENCRYPTION and rebuild the configuration cache.'];
        }

        $this->warn('WARNING OUTBOUND_ACCEPT_LEGACY_ENCRYPTION=true accepts encrypted values that are not tied to their row ('.implode(', ', $legacyColumns).'). Run outbound:reencrypt, then remove it.');

        return [];
    }

    /**
     * Recorded beta migrations may predate the final create migrations.
     * Report the affected fields even when all five tables exist.
     *
     * @return list<string>
     */
    private function schemaDriftProblems(string $table, Builder $schema): array
    {
        $columnsByName = array_column($schema->getColumns($table), null, 'name');
        $fix = 'see UPGRADING.md#upgrading-from-a-beta for a beta reset or product-owned migrations.';
        $problems = [];

        // The columns added or changed since beta.4 can all be null.
        $nullableColumns = match ($table) {
            'webhook_endpoints' => ['organisation_id'],
            'webhook_endpoint_secrets' => ['key_ref'],
            'webhook_deliveries' => ['subject_public_id', 'claimed_triggered_by', 'organisation_id', 'payload_hash'],
            'webhook_delivery_attempts' => ['trace_id'],
            default => [],
        };

        foreach ($nullableColumns as $column) {
            if (! isset($columnsByName[$column])) {
                $problems[] = "database: column {$table}.{$column} is missing; {$fix}";
            } elseif (! $columnsByName[$column]['nullable']) {
                $problems[] = "database: column {$table}.{$column} must be nullable; {$fix}";
            }
        }

        if ($table === 'webhook_deliveries' && isset($columnsByName['payload_hash'])
            && ! in_array($columnsByName['payload_hash']['type'], ['varchar', 'varchar(160)', 'character varying(160)'], true)) {
            $problems[] = "database: column webhook_deliveries.payload_hash must be VARCHAR(160) (unbounded varchar on SQLite); {$fix}";
        }

        $signingColumns = match ($table) {
            'webhook_endpoint_secrets' => [
                'scheme' => ['VARCHAR(64) (unbounded varchar on SQLite)', ['varchar', 'varchar(64)', 'character varying(64)']],
                'key_ref' => ['TEXT', ['text']],
            ],
            'webhook_delivery_attempts' => ['signature_schemes' => ['TEXT', ['text']]],
            default => [],
        };

        foreach ($signingColumns as $column => [$expectedType, $types]) {
            if (! isset($columnsByName[$column])) {
                if (! in_array($column, $nullableColumns, true)) {
                    $problems[] = "database: column {$table}.{$column} is missing; {$fix}";
                }
            } elseif (! in_array($columnsByName[$column]['type'], $types, true)) {
                $problems[] = "database: column {$table}.{$column} must be {$expectedType}; {$fix}";
            } elseif (! in_array($column, $nullableColumns, true) && $columnsByName[$column]['nullable']) {
                $problems[] = "database: column {$table}.{$column} must be required; {$fix}";
            }
        }

        if ($table === 'webhook_delivery_attempts' && isset($columnsByName['response_excerpt'])) {
            $problems[] = "database: column webhook_delivery_attempts.response_excerpt was dropped; {$fix}";
        }

        $requiredIndexes = match ($table) {
            'webhook_endpoints' => [['organisation_id']],
            'webhook_deliveries' => [['subject_public_id'], ['claimed_triggered_by'], ['organisation_id', 'subject_public_id']],
            'webhook_delivery_attempts' => [['trace_id']],
            default => [],
        };

        foreach ($requiredIndexes as $indexColumns) {
            if (! $schema->hasIndex($table, $indexColumns)) {
                $columnNames = implode(', ', $indexColumns);
                $problems[] = "database: index on {$table} ({$columnNames}) is missing; {$fix}";
            }
        }

        return $problems;
    }
}
