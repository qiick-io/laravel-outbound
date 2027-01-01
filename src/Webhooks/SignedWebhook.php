<?php

declare(strict_types=1);

namespace Qiick\Outbound\Webhooks;

use JsonSerializable;
use LogicException;

/**
 * Exact wire body plus Standard Webhooks headers after signing.
 *
 * @api
 */
final readonly class SignedWebhook implements JsonSerializable
{
    /**
     * @param  array{webhook-id: string, webhook-timestamp: string, webhook-signature: string}  $headers
     */
    public function __construct(
        #[\SensitiveParameter] public string $rawBody,
        #[\SensitiveParameter] public array $headers,
    ) {}

    /** @return array{} The wire body and headers can carry replayable data. */
    public function __debugInfo(): array
    {
        return [];
    }

    /** @return object Empty JSON object without the wire data. */
    public function jsonSerialize(): object
    {
        return (object) $this->__debugInfo();
    }

    /**
     * @return never
     *
     * @throws LogicException because the body and signature are replayable
     */
    public function __serialize(): array
    {
        throw new LogicException('A signed webhook must not be serialized.');
    }
}
