<?php

declare(strict_types=1);

namespace Qiick\Outbound\Webhooks;

use Error;
use SensitiveParameterValue;

/**
 * Exact wire body plus Standard Webhooks headers after signing.
 *
 * @property-read string $rawBody
 * @property-read array{webhook-id: string, webhook-timestamp: string, webhook-signature: string} $headers
 *
 * @api
 */
final readonly class SignedWebhook
{
    /** @var SensitiveParameterValue<string> */
    private SensitiveParameterValue $rawBody;

    /** @var SensitiveParameterValue<array{webhook-id: string, webhook-timestamp: string, webhook-signature: string}> */
    private SensitiveParameterValue $headers;

    /**
     * @param  array{webhook-id: string, webhook-timestamp: string, webhook-signature: string}  $headers
     */
    public function __construct(
        #[\SensitiveParameter] string $rawBody,
        #[\SensitiveParameter] array $headers,
    ) {
        $this->rawBody = new SensitiveParameterValue($rawBody);
        $this->headers = new SensitiveParameterValue($headers);
    }

    /**
     * Keep the replayable wire data accessible to the sender through explicit reads.
     *
     * @return string|array{webhook-id: string, webhook-timestamp: string, webhook-signature: string}
     */
    public function __get(string $name): string|array
    {
        return match ($name) {
            'rawBody' => $this->rawBody->getValue(),
            'headers' => $this->headers->getValue(),
            default => throw new Error('Undefined property '.self::class.'::$'.$name),
        };
    }

    public function __isset(string $name): bool
    {
        return $name === 'rawBody' || $name === 'headers';
    }
}
