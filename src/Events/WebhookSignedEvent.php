<?php

declare(strict_types=1);

namespace Qiick\Outbound\Events;

/**
 * A webhook body was signed (an alert must not carry a payload or a secret): for audit
 * and metrics. Ids and counts only, never a secret or the body.
 *
 * @api
 */
final readonly class WebhookSignedEvent
{
    public function __construct(
        public string $webhookId,
        public int $webhookTimestamp,
        public int $signatureCount,
        public int $payloadBytes,
    ) {}
}
