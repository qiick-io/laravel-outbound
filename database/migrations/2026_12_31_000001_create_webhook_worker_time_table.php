<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * The delivery worker's time account per fairness unit (an organisation, a
 * scope value, or an endpoint without either), so a unit that used much
 * worker time in one run waits behind the others in the next. The key is a
 * SHA-256 hash of the unit; the time decays with a half-life (see
 * WebhookDeliveryCoordinator), so a lost row only resets one unit's account.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('webhook_worker_time')) {
            return;
        }

        Schema::create('webhook_worker_time', function (Blueprint $table): void {
            $table->char('fairness_key', 64)->primary();
            $table->unsignedBigInteger('used_milliseconds');
            $table->dateTime('measured_at');
        });
    }

    /** Earlier versions ignore the table, and it holds no data worth keeping. */
    public function down(): void
    {
        Schema::dropIfExists('webhook_worker_time');
    }
};
