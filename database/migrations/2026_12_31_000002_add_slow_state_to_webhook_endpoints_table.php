<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * The delivery worker's standing of an endpoint: `slow_strikes` counts its
 * recent slow or timed-out attempts (they lapse one an hour), and
 * `paused_until` keeps the worker away from it after a timeout. Existing rows
 * read as "no strikes, not paused"; earlier versions ignore both columns.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('webhook_endpoints', 'slow_strikes')) {
            return;
        }

        Schema::table('webhook_endpoints', function (Blueprint $table): void {
            $table->unsignedTinyInteger('slow_strikes')->default(0);
            $table->dateTime('paused_until')->nullable();
        });
    }

    /** Both columns hold only state the worker rebuilds. */
    public function down(): void
    {
        if (! Schema::hasColumn('webhook_endpoints', 'slow_strikes')) {
            return;
        }

        Schema::table('webhook_endpoints', function (Blueprint $table): void {
            $table->dropColumn(['slow_strikes', 'paused_until']);
        });
    }
};
