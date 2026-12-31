<?php

declare(strict_types=1);

namespace Qiick\Outbound\Console\Commands;

use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Qiick\Outbound\Delivery\DatabaseDeliveryStore;

/**
 * Clears the bodies of deliveries whose retention has ended, keeping their
 * hash and length: a body can carry personal data, so it is kept only as
 * long as a redelivery may need it. It then deletes settled delivery
 * rows past `delivery_retention_days` with their attempts, and the delivery
 * worker's time accounts that have been idle for ten half-lives.
 *
 * The package schedules it daily on one server (fleet convention F9)
 * unless `outbound.webhooks.schedule` is off. Both steps delete in blocks
 * of 500 (DatabaseDeliveryStore).
 *
 * @internal
 */
final class PruneWebhookDeliveriesCommand extends Command
{
    /** @var string */
    protected $signature = 'outbound:prune-deliveries
        {--dry-run : Report what would be cleared and deleted, and change nothing}';

    /** @var string */
    protected $description = 'Clear expired webhook bodies and delete expired deliveries';

    public function handle(DatabaseDeliveryStore $store): int
    {
        // One instant for both passes, so the dry run reports what the run does.
        $now = CarbonImmutable::now('UTC');

        if ($this->option('dry-run') === true) {
            ['payloads' => $expiredBodies, 'deliveries' => $expiredDeliveries] = $store->countExpired($now);
            $this->info("Would prune {$expiredBodies} webhook delivery bodies and delete {$expiredDeliveries} webhook deliveries (dry run, nothing changed).");

            return self::SUCCESS;
        }

        $prunedBodies = $store->pruneExpiredPayloads($now);
        $deletedDeliveries = $store->deleteExpiredDeliveries($now);

        $this->info("Pruned {$prunedBodies} webhook delivery bodies and deleted {$deletedDeliveries} webhook deliveries.");
        $this->info("Deleted {$store->deleteIdleWorkerTime($now)} idle webhook worker time accounts.");

        return self::SUCCESS;
    }
}
