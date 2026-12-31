<?php

declare(strict_types=1);

use Qiick\Outbound\Laravel\OutboundServiceProvider;

/*
 * Mandatory tables are loaded by the package itself, as qiick/laravel-oidc
 * does; a product may turn that off and publish them.
 */

$packageMigrationsPath = realpath(__DIR__.'/../../../../database/migrations');

it('loads the package migrations by default', function () use ($packageMigrationsPath): void {
    $loadedPaths = array_map(realpath(...), $this->app->make('migrator')->paths());

    expect($loadedPaths)->toContain($packageMigrationsPath);
});

it('does not load the package migrations when outbound.migrations.load is off', function () use ($packageMigrationsPath): void {
    $this->configBeforeBoot = ['outbound.migrations.load' => false];
    $this->refreshApplication();
    $loadedPaths = array_map(realpath(...), $this->app->make('migrator')->paths());

    expect($loadedPaths)->not->toContain($packageMigrationsPath);
});

it('publishes the migrations under the outbound-migrations tag', function (): void {
    // A directory of its own: a file left in the shared Testbench app would break every later test process.
    $databasePath = sys_get_temp_dir().'/outbound-publish-'.bin2hex(random_bytes(4));
    $this->app->useDatabasePath($databasePath);
    $this->app->register(OutboundServiceProvider::class, force: true);

    try {
        $this->artisan('vendor:publish', ['--tag' => 'outbound-migrations'])->assertSuccessful()->run();
        $publishedMigrations = glob("{$databasePath}/migrations/*_webhook_*.php") ?: [];
    } finally {
        $this->app->make('files')->deleteDirectory($databasePath);
    }

    expect(array_map(
        static fn (string $path): string => preg_replace('/^\d{4}_\d{2}_\d{2}_\d{6}_/', '', basename($path)) ?? '',
        $publishedMigrations,
    ))->toEqualCanonicalizing([
        'create_webhook_endpoints_table.php',
        'create_webhook_endpoint_secrets_table.php',
        'create_webhook_subscriptions_table.php',
        'create_webhook_deliveries_table.php',
        'create_webhook_delivery_attempts_table.php',
        'create_webhook_encryption_conversions_table.php',
        'create_webhook_worker_time_table.php',
        'add_slow_state_to_webhook_endpoints_table.php',
    ]);
});
