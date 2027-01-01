<?php

declare(strict_types=1);

namespace Qiick\Outbound\Webhooks;

use Error;
use Qiick\Outbound\Contracts\SeenWebhookIdStoreContract;
use SensitiveParameterValue;

/**
 * Proof that one request won the claim on a `(scope, webhook-id)`.
 *
 * {@see StandardWebhookVerifier::verify()} returns it, and only it can
 * {@see SeenWebhookIdStoreContract::release()} that claim: a duplicate gets none, so
 * a generic `catch` has nothing to give back, and the random token stops a
 * request from releasing a claim another one holds.
 *
 * @property-read string $token
 *
 * @api
 */
final readonly class WebhookIdClaim
{
    /** @var SensitiveParameterValue<string> */
    private SensitiveParameterValue $token;

    public function __construct(
        public string $scope,
        public string $webhookId,
        #[\SensitiveParameter] string $token,
    ) {
        $this->token = new SensitiveParameterValue($token);
    }

    /** The lease token is accessible to claim stores through explicit reads. */
    public function __get(string $name): string
    {
        if ($name !== 'token') {
            throw new Error('Undefined property '.self::class.'::$'.$name);
        }

        return $this->token->getValue();
    }

    public function __isset(string $name): bool
    {
        return $name === 'token';
    }

    public static function generate(string $scope, string $webhookId): self
    {
        return new self($scope, $webhookId, bin2hex(random_bytes(16)));
    }
}
