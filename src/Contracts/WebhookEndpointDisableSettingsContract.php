<?php

declare(strict_types=1);

namespace Qiick\Outbound\Contracts;

use Qiick\Outbound\Delivery\WebhookEndpointDisableSettingsData;
use Qiick\Outbound\Models\WebhookEndpoint;

/**
 * Reads a product's effective auto-disable defaults for the endpoint's scope.
 *
 * @api
 */
interface WebhookEndpointDisableSettingsContract
{
    /**
     * Return null to use the package defaults when product settings are unavailable.
     * The endpoint's explicit auto_disable value takes precedence.
     */
    public function settingsFor(WebhookEndpoint $endpoint): ?WebhookEndpointDisableSettingsData;
}
