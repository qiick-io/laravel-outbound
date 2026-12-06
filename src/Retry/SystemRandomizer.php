<?php

declare(strict_types=1);

namespace Qiick\Outbound\Retry;

use Qiick\Outbound\Contracts\JitterSourceContract;

/**
 * Cryptographically secure {@see JitterSourceContract} backed by {@see random_int()}.
 *
 * @api
 */
final class SystemRandomizer implements JitterSourceContract
{
    public function intBetween(int $min, int $max): int
    {
        if ($min > $max) {
            throw new \InvalidArgumentException('Randomizer minimum must not exceed maximum.');
        }

        return random_int($min, $max);
    }
}
