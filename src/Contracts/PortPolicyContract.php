<?php

declare(strict_types=1);

namespace Qiick\Outbound\Contracts;

use Qiick\Outbound\Ssrf\UrlGuardOptions;

/**
 * Optional product port policy. Null on {@see UrlGuardOptions} means any port after
 * the SSRF checks; the chosen port is always part of the CONNECT_TO pin.
 *
 * @api
 */
interface PortPolicyContract
{
    public function allows(int $port, string $scheme): bool;
}
