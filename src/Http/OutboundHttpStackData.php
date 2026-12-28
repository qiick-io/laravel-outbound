<?php

declare(strict_types=1);

namespace Qiick\Outbound\Http;

use Illuminate\Http\Client\Factory as HttpFactory;
use Qiick\Outbound\Contracts\HostResolverContract;
use Qiick\Outbound\Contracts\MetadataPolicyContract;
use Qiick\Outbound\Ssrf\RemoteUrlGuard;

/**
 * An isolated URL guard and pinned client sharing one destination policy.
 *
 * @api
 */
final readonly class OutboundHttpStackData
{
    private function __construct(
        public RemoteUrlGuard $guard,
        public PinnedHttpClient $client,
    ) {}

    /**
     * Create a stack with caller-owned destination settings.
     *
     * The optional metadata policy adds hosts or addresses to the guard's
     * built-in refusals, even when private hosts are allowed.
     * The client sends directly with package request defaults. Resolve the
     * container client for deployment HTTP settings and blocked-request events.
     */
    public static function make(
        HostResolverContract $hostResolver,
        bool $allowPrivateHosts = false,
        bool $httpsOnly = true,
        OutboundHttpLimits $limits = new OutboundHttpLimits,
        ?HttpFactory $httpFactory = null,
        ?MetadataPolicyContract $metadataPolicy = null,
    ): OutboundHttpStackData {
        $guard = new RemoteUrlGuard($hostResolver, $allowPrivateHosts, $httpsOnly, $metadataPolicy);
        $client = new PinnedHttpClient($httpFactory ?? new HttpFactory, $guard, $limits);

        return new self($guard, $client);
    }
}
