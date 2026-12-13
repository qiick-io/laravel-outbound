<?php

declare(strict_types=1);

namespace Qiick\Outbound\Webhooks;

use Qiick\Outbound\Contracts\SeenWebhookIdStoreContract;

/**
 * {@see CacheSeenWebhookIdStore} refused the configured cache driver.
 *
 * Thrown when the store is constructed (and therefore when the container resolves
 * {@see SeenWebhookIdStoreContract} or {@see StandardWebhookVerifier}). Redis and
 * database locks support atomic owner-checked release. Array is tests-only.
 *
 * @api
 */
final class UnsupportedWebhookIdCacheStoreException extends WebhookException {}
