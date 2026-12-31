<?php

declare(strict_types=1);

use Illuminate\Cache\ArrayLock;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Qiick\Outbound\Contracts\HostResolverContract;
use Qiick\Outbound\Contracts\UserPublicIdResolverContract;
use Qiick\Outbound\Models\WebhookDelivery;
use Qiick\Outbound\Models\WebhookEndpoint;
use Qiick\Outbound\Ssrf\DnsProcessFunctionsFake;
use Qiick\Outbound\Testing\FakeHostResolver;

require_once __DIR__.'/../Support/DnsProcessFunctions.php';

/*
 * Fleet convention F2: `outbound:check` validates what the boot cannot (the
 * dedupe store, the tables) and exits non-zero, for the deploy pipeline. A
 * config value of the wrong type already stops the boot (F1).
 */

beforeEach(function (): void {
    // The test database migrates on first use: before a test changes the
    // environment (production asks to confirm) or the users table the
    // migrations reference.
    expect(Schema::hasTable('webhook_endpoints'))->toBeTrue();
});

it('passes on a migrated database with a usable dedupe store', function (): void {
    $this->artisan('outbound:check')
        ->expectsOutput('outbound: configuration and environment are ready.')
        ->doesntExpectOutputToContain('WARNING OUTBOUND_')
        ->assertSuccessful();
});

it('warns about active outbound trust exceptions without blocking deployment', function (string $relaxedKey, bool $relaxedValue, string $activeWarning, string $inactiveWarning): void {
    config()->set($relaxedKey, $relaxedValue);

    $this->artisan('outbound:check')
        ->expectsOutputToContain($activeWarning)
        ->doesntExpectOutputToContain($inactiveWarning)
        ->assertSuccessful();
})->with([
    'plain HTTP' => [
        'outbound.ssrf.https_only', false,
        'WARNING OUTBOUND_HTTPS_ONLY=false', 'WARNING OUTBOUND_ALLOW_PRIVATE_HOSTS=true',
    ],
    'private networks' => [
        'outbound.ssrf.allow_private_hosts', true,
        'WARNING OUTBOUND_ALLOW_PRIVATE_HOSTS=true', 'WARNING OUTBOUND_HTTPS_ONLY=false',
    ],
]);

it('fails on rows in a legacy encryption format, and only warns while the upgrade switch is on', function (): void {
    $endpoint = (new WebhookEndpoint)->forceFill(['url' => 'https://hooks.example.com', 'headers' => ['a' => 'b']]);
    $endpoint->save();
    $this->artisan('outbound:check')->doesntExpectOutputToContain('LEGACY')->assertSuccessful();
    $endpoint->secrets()->make()->forceFill(['secret' => 'whsec_x'])->save();
    (new WebhookDelivery)->usePayload('{}')->forceFill([
        'endpoint_id' => $endpoint->id, 'event_id' => 'msg_1', 'event_type' => 'a', 'occurred_at' => now(),
        'payload_version' => '1', 'max_attempts' => 1, 'payload_expires_at' => now(),
    ])->save();

    reopenLegacyConversion();

    foreach (['webhook_endpoints' => 'headers', 'webhook_endpoint_secrets' => 'secret', 'webhook_deliveries' => 'payload'] as $table => $column) {
        $current = DB::table($table)->value($column);
        DB::table($table)->update([$column => 'v1'.substr((string) $current, 2)]);
        config()->set('outbound.encryption.should_accept_legacy', false);
        $this->artisan('outbound:check')
            ->expectsOutput("database: {$table}.{$column} holds rows in a legacy encryption format, which are refused; see UPGRADING.md#encrypted-columns.")
            ->assertFailed();

        config()->set('outbound.encryption.should_accept_legacy', true);
        $this->artisan('outbound:check')
            ->expectsOutput("WARNING OUTBOUND_ACCEPT_LEGACY_ENCRYPTION=true accepts encrypted values that are not tied to their row ({$table}.{$column}). Run outbound:reencrypt, then remove it.")
            ->assertSuccessful();
        DB::table($table)->update([$column => $current]);
    }
});

it('fails when the legacy encryption switch is still on with no legacy rows left', function (bool $hasCurrentRow): void {
    if ($hasCurrentRow) {
        (new WebhookEndpoint)->forceFill(['url' => 'https://hooks.example.com', 'headers' => ['a' => 'b']])->save();
    }

    config()->set('outbound.encryption.should_accept_legacy', true);

    $this->artisan('outbound:check')
        ->expectsOutput('outbound.encryption.should_accept_legacy: no legacy rows are left; remove OUTBOUND_ACCEPT_LEGACY_ENCRYPTION and rebuild the configuration cache.')
        ->assertFailed();
})->with(['no rows' => false, 'current rows' => true]);

it('fails on a legacy row and on the switch once the conversion is recorded', function (): void {
    $endpoint = (new WebhookEndpoint)->forceFill(['url' => 'https://hooks.example.com', 'headers' => ['a' => 'b']]);
    $endpoint->save();
    DB::table('webhook_endpoints')->update(['headers' => 'v1'.substr((string) DB::table('webhook_endpoints')->value('headers'), 2)]);
    config()->set('outbound.encryption.should_accept_legacy', true);

    $this->artisan('outbound:check')
        ->expectsOutput('database: webhook_endpoints.headers holds rows in a legacy encryption format, which are refused; see UPGRADING.md#encrypted-columns.')
        ->expectsOutput('outbound.encryption.should_accept_legacy: has no effect once webhook_encryption_conversions records the conversion; remove OUTBOUND_ACCEPT_LEGACY_ENCRYPTION and rebuild the configuration cache.')
        ->doesntExpectOutputToContain('Run outbound:reencrypt, then remove it.')
        ->assertFailed();
});

it('warns when no legacy rows are left and the conversion is not recorded', function (): void {
    $warning = 'WARNING database: no legacy encrypted rows are left, but the conversion is not recorded as complete. Run outbound:reencrypt once.';
    $this->artisan('outbound:check')->doesntExpectOutput($warning)->assertSuccessful();

    reopenLegacyConversion();
    $this->artisan('outbound:check')->expectsOutput($warning)->assertSuccessful();

    (new WebhookEndpoint)->forceFill(['url' => 'https://hooks.example.com', 'headers' => ['a' => 'b']])->save();
    DB::table('webhook_endpoints')->update(['headers' => 'v1:legacy']);
    $this->artisan('outbound:check')->doesntExpectOutput($warning)->assertFailed();
});

it('flags former signing column types even after the tables are migrated', function (): void {
    Schema::table('webhook_endpoint_secrets', function (Blueprint $table): void {
        $table->string('scheme', 8)->default('v1')->change();
        $table->string('key_ref', 191)->nullable()->change();
    });
    Schema::table('webhook_delivery_attempts', function (Blueprint $table): void {
        $table->string('signature_schemes', 32)->change();
    });

    $check = $this->artisan('outbound:check')
        ->expectsOutputToContain('webhook_endpoint_secrets.key_ref must be TEXT')
        ->expectsOutputToContain('webhook_delivery_attempts.signature_schemes must be TEXT');

    if (DB::connection()->getDriverName() !== 'sqlite') {
        $check->expectsOutputToContain('webhook_endpoint_secrets.scheme must be VARCHAR(64)');
    }

    $check->assertFailed();
})->group('schema-validation');

it('gives the probe a short TTL and releases the claim on success', function (): void {
    $cache = new class extends ArrayStore
    {
        public array $seenTtls = [];

        public function lock($name, $seconds = 0, $owner = null): Lock
        {
            $this->seenTtls[] = $seconds;

            return parent::lock($name, $seconds, $owner);
        }
    };
    $this->app->instance(CacheRepository::class, new Repository($cache));
    app(Schedule::class)->call(static fn () => null);

    $this->artisan('outbound:check')->assertSuccessful();

    expect($cache->seenTtls[0])->toBe(60)
        ->and($cache->locks)->toBe([]);
});

it('fails on a dedupe store that is not shared between processes', function (): void {
    $this->app->detectEnvironment(fn (): string => 'production');
    config()->set('cache.default', 'array');

    $this->artisan('outbound:check')
        ->expectsOutputToContain('cache.default: CacheSeenWebhookIdStore refuses ArrayStore outside tests')
        ->assertFailed();
});

it('fails on a webhook schema from an older beta, naming each column and the fix', function (): void {
    // The shape a product kept from before 0.2.0-beta.4: tables present, columns stale.
    Schema::drop('webhook_delivery_attempts');
    Schema::drop('webhook_deliveries');
    Schema::create('webhook_deliveries', static function (Blueprint $table): void {
        $table->id();
        $table->integer('payload_hash');
        $table->uuid('organisation_id');
    });
    Schema::create('webhook_delivery_attempts', static function (Blueprint $table): void {
        $table->id();
        $table->text('response_excerpt')->nullable();
    });

    $fix = 'see UPGRADING.md#upgrading-from-a-beta for a beta reset or product-owned migrations.';

    $this->artisan('outbound:check')
        ->expectsOutput("database: column webhook_deliveries.subject_public_id is missing; {$fix}")
        ->expectsOutput("database: column webhook_deliveries.claimed_triggered_by is missing; {$fix}")
        ->expectsOutput("database: column webhook_deliveries.organisation_id must be nullable; {$fix}")
        ->expectsOutput("database: column webhook_deliveries.payload_hash must be nullable; {$fix}")
        ->expectsOutput("database: column webhook_deliveries.payload_hash must be VARCHAR(160) (unbounded varchar on SQLite); {$fix}")
        ->expectsOutput("database: index on webhook_deliveries (subject_public_id) is missing; {$fix}")
        ->expectsOutput("database: index on webhook_deliveries (claimed_triggered_by) is missing; {$fix}")
        ->expectsOutput("database: index on webhook_deliveries (organisation_id, subject_public_id) is missing; {$fix}")
        ->expectsOutput("database: column webhook_delivery_attempts.trace_id is missing; {$fix}")
        ->expectsOutput("database: column webhook_delivery_attempts.signature_schemes is missing; {$fix}")
        ->expectsOutput("database: column webhook_delivery_attempts.response_excerpt was dropped; {$fix}")
        ->expectsOutput("database: index on webhook_delivery_attempts (trace_id) is missing; {$fix}")
        ->assertFailed();
})->group('schema-validation');

it('fails on the latest beta organisation schema even though all webhook tables exist', function (): void {
    Schema::table('webhook_endpoints', function (Blueprint $table): void {
        $table->dropIndex(['organisation_id']);
        $table->dropColumn('organisation_id');
    });
    Schema::table('webhook_deliveries', function (Blueprint $table): void {
        $table->dropIndex(['organisation_id', 'subject_public_id']);
        $table->dropColumn('organisation_id');
    });

    $this->artisan('outbound:check')
        ->expectsOutputToContain('database: column webhook_endpoints.organisation_id is missing')
        ->expectsOutputToContain('database: column webhook_deliveries.organisation_id is missing')
        ->expectsOutputToContain('database: index on webhook_endpoints (organisation_id) is missing')
        ->expectsOutputToContain('database: index on webhook_deliveries (organisation_id, subject_public_id) is missing')
        ->assertFailed();
})->group('schema-validation');

it('requires the delivery organisation index to lead with the organisation', function (): void {
    Schema::table('webhook_deliveries', function (Blueprint $table): void {
        $table->dropIndex(['organisation_id', 'subject_public_id']);
        $table->index(['subject_public_id', 'organisation_id']);
    });

    $this->artisan('outbound:check')
        ->expectsOutputToContain('database: index on webhook_deliveries (organisation_id, subject_public_id) is missing')
        ->assertFailed();
});

it('fails on a missing webhook table, naming it', function (): void {
    Schema::drop('webhook_delivery_attempts');
    Schema::drop('webhook_encryption_conversions');

    $this->artisan('outbound:check')
        ->expectsOutput('database: table webhook_delivery_attempts is missing (run the migrations).')
        ->expectsOutput('database: table webhook_encryption_conversions is missing (run the migrations).')
        ->assertFailed();
})->group('schema-validation');

it('inspects every package model table on its connection', function (string $table): void {
    $originalConnection = DB::getDefaultConnection();
    config()->set('database.connections.outbound_probe', ['driver' => 'sqlite', 'database' => ':memory:']);
    $schema = Schema::connection('outbound_probe');

    try {
        foreach (['users', 'webhook_endpoints', 'webhook_endpoint_secrets', 'webhook_subscriptions', 'webhook_deliveries', 'webhook_delivery_attempts'] as $expectedTable) {
            if ($expectedTable !== $table) {
                $schema->create($expectedTable, static fn (Blueprint $blueprint) => $blueprint->id());
            }
        }

        DB::setDefaultConnection('outbound_probe');

        $check = $this->artisan('outbound:check')
            ->expectsOutput("database: table {$table} is missing (run the migrations).");

        if ($table !== 'webhook_deliveries') {
            // A missing table does not stop the column checks of the tables after it.
            $check->expectsOutputToContain('database: column webhook_deliveries.subject_public_id is missing')
                ->expectsOutputToContain('database: column webhook_deliveries.payload_hash is missing')
                ->doesntExpectOutputToContain('payload_hash must be');
        }

        if ($table !== 'webhook_endpoint_secrets') {
            $check->expectsOutputToContain('database: column webhook_endpoint_secrets.scheme is missing');
        }

        $check->assertFailed()->run();
    } finally {
        DB::setDefaultConnection($originalConnection);
        DB::purge('outbound_probe');
    }
})->with(['webhook_endpoints', 'webhook_endpoint_secrets', 'webhook_subscriptions', 'webhook_deliveries']);

it('fails on a users table that does not exist, naming the key', function (): void {
    config()->set('outbound.webhooks.users_table', 'accounts');

    $this->artisan('outbound:check')
        ->expectsOutput('outbound.webhooks.users_table: table accounts is missing.')
        ->doesntExpectOutputToContain('has no public_id column')
        ->assertFailed();
});

it('warns without failing when the default resolver finds no public id on the users table', function (): void {
    $warning = 'WARNING outbound.webhooks.users_table: table users has no public_id column';

    $this->artisan('outbound:check')->expectsOutputToContain($warning)->assertSuccessful();

    Schema::table('users', function (Blueprint $table): void {
        $table->uuid('public_id')->nullable();
    });

    try {
        $this->artisan('outbound:check')->doesntExpectOutputToContain($warning)->assertSuccessful();
    } finally {
        // MySQL commits a schema change, so the test transaction cannot undo it.
        Schema::dropColumns('users', 'public_id');
    }
});

it('does not warn about the users public id when the product resolves it or has no users table', function (?string $usersTable, bool $hasOwnResolver): void {
    config()->set('outbound.webhooks.users_table', $usersTable);

    if ($hasOwnResolver) {
        $this->app->instance(UserPublicIdResolverContract::class, new class implements UserPublicIdResolverContract
        {
            public function publicId(int $userId): ?string
            {
                return null;
            }
        });
    }

    $this->artisan('outbound:check')->doesntExpectOutputToContain('has no public_id column')->assertSuccessful();
})->with(['own resolver' => ['users', true], 'empty table' => ['', false], 'null table' => [null, false]]);

it('fails on a database cache missing a required table', function (string $configKey): void {
    config()->set('cache.default', 'database');
    config()->set($configKey, 'missing_cache');

    $this->artisan('outbound:check')
        ->expectsOutput('cache.default: the webhook id dedupe store cannot claim an id ('.QueryException::class.').')
        ->assertFailed();
})->with(['cache.stores.database.table', 'cache.stores.database.lock_table']);

it('skips the users table when the product leaves it empty, as the migrations do', function (?string $usersTable): void {
    config()->set('outbound.webhooks.users_table', $usersTable);

    $this->artisan('outbound:check')->assertSuccessful();
})->with(['empty' => [''], 'null' => [null]]);

it('fails deploy checks on a scheduled deprecated outbound command', function (string $legacy, string $replacement): void {
    config()->set('outbound.webhooks.schedule', false);
    app(Schedule::class)->command($legacy);

    $this->artisan('outbound:check')
        ->expectsOutput("schedule: replace {$legacy} with {$replacement}.")
        ->assertFailed();
})->with([
    'work' => ['outbound:webhooks:work', 'outbound:work-deliveries'],
    'prune' => ['outbound:webhooks:prune', 'outbound:prune-deliveries'],
]);

it('no longer registers the beta command names', function (): void {
    expect(Artisan::all())
        ->toHaveKeys(['outbound:work-deliveries', 'outbound:prune-deliveries'])
        ->not->toHaveKey('outbound:webhooks:work')
        ->not->toHaveKey('outbound:webhooks:prune');
});

it('fails on a product prune schedule while the package owns the schedule', function (string $command): void {
    app(Schedule::class)->command($command);

    $this->artisan('outbound:check')
        ->expectsOutput("schedule: remove {$command}; the package schedules outbound:prune-deliveries.")
        ->assertFailed();
})->with(['outbound:webhooks:prune', 'outbound:prune-deliveries']);

it('fails when the cache reports that it did not record the probe', function (): void {
    $this->app->instance(CacheRepository::class, new Repository(new class extends ArrayStore
    {
        public function lock($name, $seconds = 0, $owner = null): Lock
        {
            return new class($this, $name, $seconds, $owner) extends ArrayLock
            {
                public function acquire(): bool
                {
                    return false;
                }
            };
        }
    }));

    $this->artisan('outbound:check')
        ->expectsOutput('cache.default: the webhook id dedupe store did not record the probe claim.')
        ->assertFailed();
});

it('reports a cache resolution exception without printing its message', function (): void {
    $this->app->bind(CacheRepository::class, static fn () => throw new RuntimeException('fixture cache error'));

    $this->artisan('outbound:check')
        ->expectsOutput('cache.default: could not resolve the webhook id dedupe store (RuntimeException).')
        ->doesntExpectOutputToContain('fixture cache error')
        ->assertFailed();
});

it('fails when the configured scope column is missing', function (): void {
    config()->set('outbound.webhooks.scope_column', 'project_id');

    $this->artisan('outbound:check')
        ->expectsOutput('outbound.webhooks.scope_column: column webhook_endpoints.project_id is missing.')
        ->assertFailed();
});

it('says that a numeric scope column takes an integer', function (string $columnType, bool $isNumeric): void {
    Schema::table('webhook_endpoints', function (Blueprint $table) use ($columnType): void {
        $table->{$columnType}('project_id')->nullable();
    });
    config()->set('outbound.webhooks.scope_column', 'project_id');

    $check = $this->artisan('outbound:check');
    $message = 'outbound.webhooks.scope_column: webhook_endpoints.project_id is numeric, so dispatch() takes an integer scope, never a public id.';
    $isNumeric ? $check->expectsOutput($message) : $check->doesntExpectOutput($message);
    $check->assertSuccessful();
})->with(['integer' => ['unsignedBigInteger', true], 'UUID' => ['uuid', false]]);

it('checks no scope column when none is configured or the table is missing', function (?string $scopeColumn, bool $hasTable): void {
    config()->set('outbound.webhooks.scope_column', $scopeColumn);

    if (! $hasTable) {
        Schema::rename('webhook_endpoints', 'webhook_endpoints_moved');
    }

    try {
        $this->artisan('outbound:check')
            ->doesntExpectOutputToContain('outbound.webhooks.scope_column')
            ->assertExitCode($hasTable ? 0 : 1);
    } finally {
        if (! $hasTable) {
            Schema::rename('webhook_endpoints_moved', 'webhook_endpoints');
        }
    }
})->with(['null' => [null, true], 'empty' => ['', true], 'no table' => ['project_id', false]]);

it('warns when nothing on the schedule sends the deliveries', function (bool $isScheduled): void {
    if ($isScheduled) {
        app(Schedule::class)->command('outbound:work-deliveries --limit=100')->everyFiveSeconds();
    }

    $check = $this->artisan('outbound:check');
    $warning = 'WARNING schedule: outbound:work-deliveries is not scheduled';
    $isScheduled ? $check->doesntExpectOutputToContain($warning) : $check->expectsOutputToContain($warning);
    $check->assertSuccessful();
})->with(['unscheduled' => false, 'scheduled' => true]);

it('fails when the default resolver cannot start its lookup helper', function (bool $hasOwnResolver): void {
    if ($hasOwnResolver) {
        $this->app->instance(HostResolverContract::class, new FakeHostResolver);
    }

    DnsProcessFunctionsFake::during([
        'Qiick\\Outbound\\Ssrf\\function_exists' => static fn (string $function): bool => $function !== 'proc_open',
    ], function () use ($hasOwnResolver): void {
        $check = $this->artisan('outbound:check');

        $hasOwnResolver
            ? $check->assertSuccessful()->run()
            : $check->expectsOutput('php: proc_open is disabled, so no webhook is sent to a host name. Remove it from disable_functions for the delivery workers.')->assertFailed()->run();
    });
})->with([false, true]);
