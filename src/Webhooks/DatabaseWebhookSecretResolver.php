<?php

declare(strict_types=1);

namespace Qiick\Outbound\Webhooks;

use Carbon\CarbonImmutable;
use Qiick\Outbound\Contracts\WebhookSecretResolverContract;
use Qiick\Outbound\Models\WebhookEndpoint;
use Qiick\Outbound\Models\WebhookEndpointSecret;

/**
 * Default {@see WebhookSecretResolverContract} over `webhook_endpoint_secrets`.
 *
 * Which rows sign is {@see WebhookEndpointSecret::scopeSigningAt()}. The set
 * fails closed: an endpoint without exactly one active primary does not sign,
 * because two primaries mean a rotation went wrong outside
 * {@see SecretRotator}, and signing with an old key alone would hide that.
 * The `max_secrets` cap is the signer's: a set above it is refused there.
 *
 * @api
 */
final class DatabaseWebhookSecretResolver implements WebhookSecretResolverContract
{
    public function signingSetFor(WebhookEndpoint $endpoint): WebhookSigningSet
    {
        // Hard maximum: outbound.webhooks.max_secrets is refused outside 1–4
        // at boot and at rotation, so this signing set cannot grow with users.
        $signingSecrets = $endpoint->secrets()
            ->signingAt(CarbonImmutable::now())
            ->orderByDesc('is_primary')
            ->orderByDesc('expires_at')
            ->orderByDesc('id')
            ->get();

        $primaryCount = $signingSecrets->where('is_primary', true)->count();

        if ($primaryCount === 0) {
            throw new WebhookException('Webhook endpoint has no active primary signing secret.');
        }

        if ($primaryCount > 1) {
            throw new WebhookException('Webhook endpoint has more than one active primary signing secret.');
        }

        $secretsByPublicId = [];

        foreach ($signingSecrets as $signingSecret) {
            $secretsByPublicId[$signingSecret->public_id] = $this->parse($signingSecret);
        }

        return new WebhookSigningSet($secretsByPublicId);
    }

    /**
     * @throws WebhookException when the row has no bytes or they do not parse
     */
    private function parse(WebhookEndpointSecret $signingSecret): WebhookSecret
    {
        $serialized = $signingSecret->secret;

        if ($serialized === null) {
            throw new WebhookException('Webhook signing secret has no secret bytes.');
        }

        return WebhookSecret::parse($serialized);
    }
}
