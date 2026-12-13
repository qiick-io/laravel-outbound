<?php

declare(strict_types=1);

namespace Qiick\Outbound\Delivery;

use Carbon\CarbonImmutable;
use Qiick\Outbound\Contracts\WebhookEndpointDisableSettingsContract;
use Qiick\Outbound\Enums\WebhookEndpointDisabledReasonEnum;
use Qiick\Outbound\Models\WebhookEndpoint;

/**
 * Decides, after a failed attempt, whether an endpoint is disabled.
 *
 * The maintainer's decision of 2026-11-22, on by default in every
 * product: 410 Gone disables at once (Standard Webhooks "Delivery success
 * and failure": the sender should disable the endpoint); otherwise an
 * endpoint is disabled once it has had no successful attempt for
 * `no_success_days` (its streak started at least that long ago) and at least
 * `min_consecutive_failures` failed attempts in a row. Five days is longer
 * than one full 75 h schedule, so at least one delivery has used every retry
 * first. The endpoint's `auto_disable` overrides the product default.
 *
 * @internal
 */
final class EndpointDisablePolicy
{
    public function __construct(private readonly ?WebhookEndpointDisableSettingsContract $settings = null) {}

    public function settingsFor(WebhookEndpoint $endpoint): WebhookEndpointDisableSettingsData
    {
        return $this->settings?->settingsFor($endpoint) ?? new WebhookEndpointDisableSettingsData;
    }

    /**
     * @param  WebhookEndpoint  $endpoint  with its failure streak after the attempt
     * @param  int|null  $httpStatus  the attempt's status; null without a response
     */
    public function reasonToDisable(WebhookEndpoint $endpoint, ?int $httpStatus, CarbonImmutable $now, WebhookEndpointDisableSettingsData $settings): ?WebhookEndpointDisabledReasonEnum
    {
        if (! ($endpoint->auto_disable ?? $settings->isEnabled)) {
            return null;
        }

        if ($httpStatus === 410) {
            return WebhookEndpointDisabledReasonEnum::GoneHttp410;
        }

        $failingSince = $endpoint->failing_since;

        if ($failingSince === null || $endpoint->consecutive_failures < $settings->minConsecutiveFailures) {
            return null;
        }

        return $failingSince <= $now->subDays($settings->noSuccessDays) ? WebhookEndpointDisabledReasonEnum::AutoFailure : null;
    }

    /**
     * The streak the endpoint must still have when the switch is made, so a
     * success another worker records meanwhile cancels the disable: the full
     * thresholds for the failure streak, at least the one failure for 410.
     *
     * @return array{minConsecutiveFailures: int, failingSinceAtLatest: CarbonImmutable|null}
     */
    public function streakStillRequired(WebhookEndpointDisabledReasonEnum $reason, CarbonImmutable $now, WebhookEndpointDisableSettingsData $settings): array
    {
        return $reason === WebhookEndpointDisabledReasonEnum::AutoFailure
            ? ['minConsecutiveFailures' => $settings->minConsecutiveFailures, 'failingSinceAtLatest' => $now->subDays($settings->noSuccessDays)]
            : ['minConsecutiveFailures' => 1, 'failingSinceAtLatest' => null];
    }
}
