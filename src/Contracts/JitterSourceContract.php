<?php

declare(strict_types=1);

namespace Qiick\Outbound\Contracts;

/**
 * Injectable integer source for retry jitter (tests use a fixed sequence).
 *
 * @api
 */
interface JitterSourceContract
{
    /**
     * @throws \InvalidArgumentException when $min > $max
     */
    public function intBetween(int $min, int $max): int;
}
