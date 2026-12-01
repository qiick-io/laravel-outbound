<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * One row per webhook destination a product registers.
 *
 * The package owns the table name (standards review R1 and the 2026-11-22
 * standard-names decision): it is not configurable. `organisation_id` is the
 * fleet's standard tenant column (lowercase UUID, no foreign key: the product
 * owns its organisations table), so erasure and export by organisation work
 * the same in every product (decision 2026-12-01, superseding review R2). A
 * product that also scopes endpoints by its own dimension (a project) adds that
 * column with its own migration and names it in `outbound.webhooks.scope_column`.
 *
 * Nullable policy columns (`https_only`, `timeout_seconds`, `auto_disable`, …)
 * mean "use the config value", so a config change reaches every endpoint that
 * never overrode it. `public_id` is the only id that leaves the database, and
 * it is also the Standard Webhooks `v2a` endpoint id (review M15), so it never
 * changes.
 *
 * `headers` holds the endpoint's static request headers, which often carry an
 * `Authorization` token or an API key, so it is `text` under Laravel's
 * versioned encrypted `array` cast (`VersionedEncryptedCast`) rather than `json`: ciphertext is not valid JSON.
 *
 * There is no generic `schema_version` column: `payload_version` here and on a
 * delivery, and `scheme` on a secret, are the version fields. No consumer reads
 * a row-level version, so adding one would be an unused column (decision 3 of
 * the pre-1.0 schema review).
 *
 * Every date column is a `dateTime`, including the Laravel timestamps, so no
 * engine creates a MySQL `TIMESTAMP` with its 2038 limit and session-time-zone
 * conversion. PHP writes the values in UTC. The Laravel timestamps are
 * explicit non-null columns with no database default; `deleted_at` stays
 * nullable for soft deletes.
 *
 * Until the package's 1.0.0, schema changes edit this create migration
 * (2026-11-22 package-migrations-before-stable decision).
 */
return new class extends Migration
{
    public function up(): void
    {
        $usersTable = config('outbound.webhooks.users_table');

        Schema::create('webhook_endpoints', function (Blueprint $table) use ($usersTable): void {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->uuid('organisation_id')->nullable()->index();
            $table->string('name', 191)->nullable();
            $table->string('description', 500)->nullable();
            $table->string('url', 2048);
            $table->boolean('is_active')->default(true)->index();
            $table->dateTime('disabled_at')->nullable();
            $table->string('disabled_reason', 32)->nullable();
            $table->dateTime('failing_since')->nullable();
            $table->unsignedInteger('consecutive_failures')->default(0);
            $table->dateTime('last_success_at')->nullable();
            $table->dateTime('last_failure_at')->nullable();
            $table->string('payload_version', 32)->default('1');
            $table->string('legacy_profile', 64)->nullable();
            $table->boolean('https_only')->nullable();
            // Never null: an endpoint reaches private hosts only once the product
            // sets it, and only under ssrf.allow_private_hosts.
            $table->boolean('allow_private_hosts')->default(false);
            $table->unsignedSmallInteger('timeout_seconds')->nullable();
            $table->unsignedSmallInteger('max_concurrency')->nullable();
            $table->unsignedInteger('rate_limit_per_minute')->nullable();
            // The throttle's state (standards review S7): the minute window the
            // claim counts attempts in, and since when an overload answer
            // (429, 502, 503, 504) has halved the concurrency.
            $table->dateTime('rate_window_started_at')->nullable();
            $table->unsignedInteger('rate_window_attempts')->default(0);
            $table->dateTime('throttled_at')->nullable();
            $table->string('retry_preset', 32)->nullable();
            $table->unsignedTinyInteger('max_attempts')->nullable();
            $table->boolean('auto_disable')->nullable();
            $table->dateTime('verified_at')->nullable();
            // JSON columns carry no literal default: MySQL and MariaDB reject one.
            $table->text('headers')->nullable();
            $table->json('metadata')->nullable();

            // Indexed: PostgreSQL and SQLite do not index a foreign key, and a user deletion would scan the table.
            $createdBy = $table->foreignId('created_by')->nullable()->index();

            if (is_string($usersTable) && $usersTable !== '') {
                $createdBy->constrained($usersTable)->nullOnDelete();
            }

            $table->dateTime('created_at');
            $table->dateTime('updated_at');
            $table->dateTime('deleted_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('webhook_endpoints');
    }
};
