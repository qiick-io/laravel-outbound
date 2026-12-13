<?php

declare(strict_types=1);

namespace Qiick\Outbound\Delivery;

use InvalidArgumentException;

/**
 * Defaults leave enough time for a full standard retry schedule.
 *
 * @api
 */
final readonly class WebhookEndpointDisableSettingsData
{
    public function __construct(
        public bool $isEnabled = true,
        public int $noSuccessDays = 5,
        public int $minConsecutiveFailures = 10,
    ) {
        if ($noSuccessDays < 1) {
            throw new InvalidArgumentException('Webhook auto-disable requires at least one day without success.');
        }

        if ($minConsecutiveFailures < 1) {
            throw new InvalidArgumentException('Webhook auto-disable requires at least one consecutive failure.');
        }
    }
}
