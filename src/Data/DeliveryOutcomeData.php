<?php

declare(strict_types=1);

namespace Qiick\Outbound\Data;

use Illuminate\Http\Client\Response;
use Qiick\Outbound\Enums\WebhookAttemptStatusEnum;

/**
 * What one attempt send produced, before it is written to storage.
 *
 * Named fields instead of a string-keyed array: the coordinator records a
 * refused attempt too, and a typo in a key would otherwise silently drop a
 * diagnostic. Null response means the send was refused before any byte went
 * out; null secret ids means the signing set was never resolved.
 *
 * @internal
 */
final readonly class DeliveryOutcomeData
{
    /**
     * @param  list<string>|null  $secretPublicIds
     */
    public function __construct(
        public WebhookAttemptStatusEnum $status,
        public ?string $errorCode,
        public ?string $errorMessage,
        public ?Response $response,
        public ?array $secretPublicIds,
    ) {}
}
