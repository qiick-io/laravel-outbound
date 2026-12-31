<?php

declare(strict_types=1);

namespace Qiick\Outbound\Console\Commands;

use Illuminate\Console\Command;
use Qiick\Outbound\Delivery\WebhookDeliveryCoordinator;

/**
 * Sends one attempt for each due webhook delivery, up to `--limit`.
 *
 * Run it from the scheduler, for example
 * `Schedule::command('outbound:work-deliveries')->everyFiveSeconds()`:
 * retries are driven by `next_attempt_at`, so the first retry (5 s) is only
 * as punctual as this schedule. Overlapping runs are safe: each delivery is
 * leased on its own, right before its send. A second worker scheduled with
 * `--skip-slow` keeps healthy endpoints clear of slow sends.
 *
 * @internal
 */
final class WorkWebhookDeliveriesCommand extends Command
{
    /** @var string */
    protected $signature = 'outbound:work-deliveries
        {--limit=50 : Most deliveries to attempt in this run}
        {--max-seconds= : Start no attempt after this many seconds (none by default)}
        {--skip-slow : Send nothing to endpoints in the slow lane (a recent slow attempt, or no success yet)}';

    /** @var string */
    protected $description = 'Send the due webhook delivery attempts';

    public function handle(WebhookDeliveryCoordinator $coordinator): int
    {
        $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        if ($limit === false) {
            $this->error('The --limit option must be a positive integer.');

            return self::FAILURE;
        }

        $maxSeconds = $this->option('max-seconds') === null
            ? null
            : filter_var($this->option('max-seconds'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        if ($maxSeconds === false) {
            $this->error('The --max-seconds option must be a positive integer.');

            return self::FAILURE;
        }

        $this->info("Sent {$coordinator->work($limit, $maxSeconds, $this->option('skip-slow') === true)} webhook delivery attempt(s).");

        return self::SUCCESS;
    }
}
