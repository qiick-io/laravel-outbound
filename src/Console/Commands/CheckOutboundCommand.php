<?php

declare(strict_types=1);

namespace Qiick\Outbound\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Qiick\Outbound\Models\WebhookDelivery;
use Qiick\Outbound\Models\WebhookDeliveryAttempt;
use Qiick\Outbound\Models\WebhookEndpoint;
use Qiick\Outbound\Models\WebhookEndpointSecret;
use Qiick\Outbound\Models\WebhookSubscription;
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
        // A failed database-backed cache query can abort the current
        // transaction on PostgreSQL. Inspect the schema before the probe.
        $problems = [...$this->tableProblems(), ...$this->scheduleProblems($schedule), ...$this->dedupeStoreProblems()];

        foreach ($problems as $problem) {
            $this->error($problem);
        }

        if ($problems !== []) {
            return self::FAILURE;
        }

        $this->info('outbound: configuration and environment are ready.');

        return self::SUCCESS;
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

            array_push($problems, ...$this->schemaDriftProblems($model->getTable(), $schema->getColumns($model->getTable())));
        }

        $usersTable = $this->laravel->make('config')->get('outbound.webhooks.users_table');

        // Null or empty: the migrations create no users foreign keys.
        if (is_string($usersTable) && $usersTable !== '' && ! Schema::connection($endpoint->getConnectionName())->hasTable($usersTable)) {
            $problems[] = "outbound.webhooks.users_table: table {$usersTable} is missing.";
        }

        return $problems;
    }

    /**
     * Pre-1.0 the `create_` migrations change in place, so a product that
     * kept an older beta schema has every table yet misses columns the code
     * writes: the first delivery would fail at runtime, not at deploy.
     *
     * @param  list<array{name: string, nullable: bool}>  $columns
     * @return list<string>
     */
    private function schemaDriftProblems(string $table, array $columns): array
    {
        $isNullableByColumn = array_column($columns, 'nullable', 'name');
        $fix = 'recreate the database (migrate:fresh) or apply the column changes in UPGRADING.md.';
        $problems = [];

        // Columns added to the `create_` migrations in 0.2.0-beta.4 and later.
        $requiredColumns = match ($table) {
            'webhook_deliveries' => ['subject_public_id', 'claimed_triggered_by'],
            'webhook_delivery_attempts' => ['trace_id'],
            default => [],
        };

        foreach ($requiredColumns as $column) {
            if (! array_key_exists($column, $isNullableByColumn)) {
                $problems[] = "database: column {$table}.{$column} is missing; {$fix}";
            }
        }

        if ($table === 'webhook_deliveries' && ($isNullableByColumn['payload_hash'] ?? true) === false) {
            $problems[] = "database: column webhook_deliveries.payload_hash must be nullable; {$fix}";
        }

        if ($table === 'webhook_delivery_attempts' && array_key_exists('response_excerpt', $isNullableByColumn)) {
            $problems[] = "database: column webhook_delivery_attempts.response_excerpt was dropped; {$fix}";
        }

        return $problems;
    }
}
