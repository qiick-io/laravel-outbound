<?php

declare(strict_types=1);

namespace Qiick\Outbound\Contracts;

use Qiick\Outbound\Models\WebhookEndpoint;
use Qiick\Outbound\Webhooks\DatabaseWebhookSecretResolver;
use Qiick\Outbound\Webhooks\WebhookException;
use Qiick\Outbound\Webhooks\WebhookSigningSet;

/**
 * Returns the secrets an endpoint signs with right now.
 *
 * The signing set is the primary secret plus the non-revoked secrets whose
 * `expires_at` is still in the future, primary first (only a bounded set of secrets may be tried).
 * The package binds {@see DatabaseWebhookSecretResolver}; a product that keeps
 * its secrets elsewhere (a vault) binds its own implementation.
 *
 * @api
 */
interface WebhookSecretResolverContract
{
    /**
     * @throws WebhookException when the endpoint cannot sign: no primary, more
     *                          than one, or a stored secret that does not parse
     */
    public function signingSetFor(WebhookEndpoint $endpoint): WebhookSigningSet;
}
