<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * One row per envelope format (`v2`) this database has finished converting to.
 * Once it is there, values in a legacy format are refused for good, whatever
 * `outbound.encryption.should_accept_legacy` says.
 *
 * A database that holds no legacy value has nothing to convert, so it is
 * recorded here: a fresh install, or one that already ran `outbound:reencrypt`
 * on 1.0.0-rc.6. Otherwise `outbound:reencrypt` writes the row, in the
 * transaction that converts the values.
 */
return new class extends Migration
{
    public function up(): void
    {
        // The table outlives a rollback, see down().
        if (! Schema::hasTable('webhook_encryption_conversions')) {
            Schema::create('webhook_encryption_conversions', function (Blueprint $table): void {
                $table->string('format', 16)->primary();
                $table->dateTime('completed_at');
            });
        }

        foreach (['webhook_endpoints' => 'headers', 'webhook_endpoint_secrets' => 'secret', 'webhook_deliveries' => 'payload'] as $encryptedTable => $column) {
            if (Schema::hasColumn($encryptedTable, $column)
                && DB::table($encryptedTable)->useWritePdo()->whereNotNull($column)->where($column, 'not like', 'v2:%')->exists()) {
                return;
            }
        }

        DB::table('webhook_encryption_conversions')->insertOrIgnore(['format' => 'v2', 'completed_at' => gmdate('Y-m-d H:i:s')]);
    }

    /**
     * Keeps the table: dropping it would let a rollback and a new `migrate`
     * open a completed conversion again. Earlier versions ignore it.
     */
    public function down(): void {}
};
