<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * The event types an endpoint receives: one row per endpoint and type, or
 * `*` for every type (standards review M2). Filtering happens on the
 * producing side, so an endpoint never receives an event it did not choose.
 *
 * Event types are case-sensitive names (`invoice.paid` is not `Invoice.Paid`).
 * The usual collations of the MySQL family compare case-insensitively and pad
 * trailing spaces, which would let the unique key refuse a distinct type and
 * the lookup match the wrong one, so on MySQL and MariaDB `event_type` uses a
 * NO PAD binary collation: `utf8mb4_0900_bin` on MySQL and
 * `utf8mb4_nopad_bin` on MariaDB. A collation, not a binary type: VARBINARY
 * becomes `bytea` on PostgreSQL.
 *
 * The `event_type` index is not redundant with the (`endpoint_id`,
 * `event_type`) unique key: that key leads with the endpoint, while fan-out
 * looks up every endpoint subscribed to one type.
 *
 * `filter` is reserved for payload filters (review L4) and unused in 1.0.
 */
return new class extends Migration
{
    public function up(): void
    {
        $connection = Schema::getConnection();
        $caseExactCollation = null;

        if (in_array($connection->getDriverName(), ['mysql', 'mariadb'], true)) {
            // Laravel strips the `-MariaDB` suffix from getServerVersion(), so
            // the driver name is the reliable signal; the version string still
            // helps a mysql connection pointed at a MariaDB server.
            $isMariaDatabase = $connection->getDriverName() === 'mariadb'
                || str_contains(strtolower((string) $connection->getServerVersion()), 'mariadb');
            $caseExactCollation = $isMariaDatabase ? 'utf8mb4_nopad_bin' : 'utf8mb4_0900_bin';
        }

        Schema::create('webhook_subscriptions', function (Blueprint $table) use ($caseExactCollation): void {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->foreignId('endpoint_id')->constrained('webhook_endpoints')->cascadeOnDelete();
            $eventType = $table->string('event_type', 191)->index();

            if (is_string($caseExactCollation)) {
                $eventType->charset('utf8mb4')->collation($caseExactCollation);
            }

            $table->json('filter')->nullable();
            $table->dateTime('created_at');
            $table->dateTime('updated_at');

            $table->unique(['endpoint_id', 'event_type']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('webhook_subscriptions');
    }
};
