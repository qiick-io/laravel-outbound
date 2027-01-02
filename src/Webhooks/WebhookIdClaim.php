<?php

declare(strict_types=1);

namespace Qiick\Outbound\Webhooks;

use JsonSerializable;
use LogicException;
use Qiick\Outbound\Contracts\SeenWebhookIdStoreContract;

/**
 * Proof that one request won the claim on a `(scope, webhook-id)`.
 *
 * {@see StandardWebhookVerifier::verify()} returns it, and only it can
 * {@see SeenWebhookIdStoreContract::release()} that claim: a duplicate gets none, so
 * a generic `catch` has nothing to give back, and the random token stops a
 * request from releasing a claim another one holds.
 *
 * @api
 */
final readonly class WebhookIdClaim implements JsonSerializable
{
    public function __construct(
        public string $scope,
        public string $webhookId,
        #[\SensitiveParameter] public string $token,
    ) {}

    /** @return array{scope: string, webhookId: string} */
    public function __debugInfo(): array
    {
        return ['scope' => $this->scope, 'webhookId' => $this->webhookId];
    }

    /** @return array{scope: string, webhookId: string} */
    public function jsonSerialize(): array
    {
        return $this->__debugInfo();
    }

    /**
     * @return never
     *
     * @throws LogicException because the claim carries a lease token
     */
    public function __serialize(): array
    {
        throw new LogicException('A webhook ID claim must not be serialized.');
    }

    public static function generate(string $scope, string $webhookId): self
    {
        return new self($scope, $webhookId, bin2hex(random_bytes(16)));
    }
}
