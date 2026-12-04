<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Bring already-migrated 0.2.0-beta.5 tables up to the RC schema.
 * Keep product columns, including legacy_profile, and leave tenant attribution
 * to the product because only it knows the organisation at dispatch time.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('webhook_endpoints', 'organisation_id')) {
            Schema::table('webhook_endpoints', static function (Blueprint $table): void {
                $table->uuid('organisation_id')->nullable();
            });
        }

        if (! Schema::hasIndex('webhook_endpoints', ['organisation_id'])) {
            Schema::table('webhook_endpoints', static function (Blueprint $table): void {
                $table->index('organisation_id');
            });
        }

        if (! Schema::hasColumn('webhook_deliveries', 'organisation_id')) {
            Schema::table('webhook_deliveries', static function (Blueprint $table): void {
                $table->uuid('organisation_id')->nullable();
            });
        }

        if (! Schema::hasIndex('webhook_deliveries', ['organisation_id', 'subject_public_id'])) {
            Schema::table('webhook_deliveries', static function (Blueprint $table): void {
                $table->index(['organisation_id', 'subject_public_id']);
            });
        }

        $columnTypes = array_column(Schema::getColumns('webhook_deliveries'), 'type', 'name');

        // SQLite already uses unbounded varchar for both declarations. On the
        // server engines, change only the known beta type so no wider host column shrinks.
        if (in_array($columnTypes['payload_hash'] ?? null, ['char(64)', 'character(64)'], true)) {
            Schema::table('webhook_deliveries', static function (Blueprint $table): void {
                // expand-safe: the wider column keeps existing bare SHA-256 digests readable.
                $table->string('payload_hash', 160)->nullable()->change();
            });
        }
    }

    public function down(): void
    {
        // Tenant snapshots and longer digests may now exist, and a fresh install
        // already owns this schema in its create migrations. Keep both intact.
    }
};
