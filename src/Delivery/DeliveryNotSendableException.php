<?php

declare(strict_types=1);

namespace Qiick\Outbound\Delivery;

use RuntimeException;

/**
 * Thrown from the before-transport check when a claimed delivery was
 * cancelled, expired, changed organisation or lost its lease before sending.
 * Only a lease that expired while still owned can count as a refusal.
 *
 * @internal
 */
final class DeliveryNotSendableException extends RuntimeException
{
    public function __construct(public readonly bool $hasOwnedLeaseExpired = false)
    {
        parent::__construct();
    }
}
