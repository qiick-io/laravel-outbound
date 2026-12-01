<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * One row per endpoint and event: the delivery log the fleet standard asks
 * for (standards review M9, M11, M12).
 *
 * `event_id` is sent as `webhook-id` on every attempt, a manual redelivery
 * included (review R7), so it is unique per endpoint and compares byte for
 * byte: on MySQL and MariaDB it, like `event_type`, uses the NO PAD binary
 * collation described in the subscriptions migration. Its own index serves a
 * lookup by `webhook-id` across endpoints (a consumer's support request), which
 * the (`endpoint_id`, `event_id`) unique key, led by the endpoint, cannot.
 *
 * `payload` is the exact raw body under the versioned encrypted envelope
 * (`VersionedEncryptedCast`: format, cipher and key id), kept until
 * `payload_expires_at` (the retention, 30 days at most; for a delivery about
 * a named person, the end of the retry plan if later; required, so the prune
 * can always delete the row) and then pruned to null;
 * `payload_hash` and `payload_bytes` stay (review R5), except that the
 * eraser clears the hash of a delivery about the person. Retries are
 * driven by `next_attempt_at` through the (`status`, `next_attempt_at`)
 * index, not by queue delays, so a retry 24 h away survives queue loss.
 *
 * `claimed_until` is the lease of a worker that is sending an attempt: the
 * per-endpoint concurrency counts the pending rows still leased, and a lease
 * left behind by a crashed worker simply expires. `exhausted_reason` says why
 * automatic retries stopped (every attempt used, a Retry-After above the cap,
 * or 410 Gone; review R4). `next_attempt_trigger` and
 * `next_attempt_triggered_by` carry a manual or bulk redelivery request to
 * the worker, which records them on the attempt and clears them (review R7).
 * `redelivery_requests` counts the requests, so a request repeated by the
 * same user while the delivery is being sent is still told apart.
 *
 * Deleting an endpoint with deliveries is refused: the log outlives a
 * soft-deleted endpoint until `outbound:prune-deliveries` deletes it, once
 * `outbound.webhooks.delivery_retention_days` have passed.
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

        $usersTable = config('outbound.webhooks.users_table');

        Schema::create('webhook_deliveries', function (Blueprint $table) use ($caseExactCollation, $usersTable): void {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->foreignId('endpoint_id')->constrained('webhook_endpoints')->restrictOnDelete();
            $eventId = $table->string('event_id', 191)->index();

            if (is_string($caseExactCollation)) {
                $eventId->charset('utf8mb4')->collation($caseExactCollation);
            }

            $eventType = $table->string('event_type', 191);

            if (is_string($caseExactCollation)) {
                $eventType->charset('utf8mb4')->collation($caseExactCollation);
            }

            $table->dateTime('occurred_at');
            $table->string('payload_version', 32);
            $table->string('status', 16)->default('pending');
            $table->unsignedSmallInteger('attempts_count')->default(0);
            $table->unsignedSmallInteger('max_attempts');
            $table->dateTime('next_attempt_at')->nullable();
            $table->dateTime('claimed_until')->nullable();
            // The asker of the attempt a worker holds the lease for: the
            // eraser unlinks it like the other user columns.
            $claimedTriggeredBy = $table->foreignId('claimed_triggered_by')->nullable()->index();

            if (is_string($usersTable) && $usersTable !== '') {
                $claimedTriggeredBy->constrained($usersTable)->nullOnDelete();
            }

            $table->string('exhausted_reason', 32)->nullable();
            $table->string('next_attempt_trigger', 16)->nullable();
            // Indexed: PostgreSQL and SQLite do not index a foreign key, and a user deletion would scan the table.
            $nextAttemptTriggeredBy = $table->foreignId('next_attempt_triggered_by')->nullable()->index();

            if (is_string($usersTable) && $usersTable !== '') {
                $nextAttemptTriggeredBy->constrained($usersTable)->nullOnDelete();
            }

            $table->unsignedInteger('redelivery_requests')->default(0);

            $table->dateTime('last_attempt_at')->nullable();
            $table->dateTime('delivered_at')->nullable();
            $table->unsignedSmallInteger('last_http_status')->nullable();
            $table->string('last_error', 500)->nullable();
            $table->longText('payload')->nullable();
            // `<algorithm>:<hex digest>` (today `sha256:`), so a new digest needs no
            // schema change; a bare 64-hex value is a legacy SHA-256. Null once the
            // eraser clears a delivery about a person: it derives from their data.
            $table->string('payload_hash', 160)->nullable();
            $table->unsignedInteger('payload_bytes');
            $table->dateTime('payload_expires_at')->index();
            $table->string('trigger', 16)->default('event');
            // The person the event is about, when the product names one at
            // dispatch: the eraser cancels their pending deliveries and drops
            // their payloads. A pseudonymous reference, never sent.
            $table->uuid('subject_public_id')->nullable()->index();
            // The endpoint's organisation when the delivery was created: a snapshot, so the
            // delivery stays in its organisation if the endpoint moves or is deleted.
            $table->uuid('organisation_id')->nullable();
            $table->json('metadata')->nullable();
            $table->dateTime('created_at');
            $table->dateTime('updated_at');

            $table->unique(['endpoint_id', 'event_id']);
            // Erasure and export by organisation select the person's deliveries in it.
            $table->index(['organisation_id', 'subject_public_id']);
            $table->index(['endpoint_id', 'created_at']);
            $table->index(['status', 'next_attempt_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('webhook_deliveries');
    }
};
