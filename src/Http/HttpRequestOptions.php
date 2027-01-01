<?php

declare(strict_types=1);

namespace Qiick\Outbound\Http;

use JsonSerializable;
use LogicException;
use Qiick\Outbound\Ssrf\UrlGuardOptions;

/**
 * Per-call options for {@see PinnedHttpClient}. A timeout or size left null
 * uses the client's default, which comes from `outbound.http` for the Laravel
 * binding.
 *
 * Timeouts must be ≥ 1 second, and timeouts and the response size ≤ the
 * config-owned {@see OutboundHttpLimits} ceilings. The total redirect-chain
 * deadline is never raisable from per-call options.
 *
 * @api
 */
final readonly class HttpRequestOptions implements JsonSerializable
{
    /**
     * @param  array<string, string>  $headers
     */
    public function __construct(
        public ?int $timeoutSeconds = null,
        public ?int $connectTimeoutSeconds = null,
        public bool $followRedirects = false,
        public int $maxRedirects = 0,
        public ?int $maxResponseBytes = null,
        #[\SensitiveParameter] public array $headers = [],
        public UrlGuardOptions $urlOptions = new UrlGuardOptions,
        /**
         * Cross-origin redirects are refused by default. When true, only
         * 301/302/303 are allowed across origins (body is dropped); 307/308
         * cross-origin is always refused because they require resending the body.
         */
        public bool $allowCrossOriginRedirects = false,
        /**
         * A shorter deadline for resolution and transport together. Null
         * keeps in-process resolution and uses the configured chain deadline.
         * Zero means the budget is spent.
         */
        public ?float $totalDeadlineSeconds = null,
    ) {}

    /** @return array<string, mixed> Operational options without wire headers. */
    public function __debugInfo(): array
    {
        return [
            'timeoutSeconds' => $this->timeoutSeconds,
            'connectTimeoutSeconds' => $this->connectTimeoutSeconds,
            'followRedirects' => $this->followRedirects,
            'maxRedirects' => $this->maxRedirects,
            'maxResponseBytes' => $this->maxResponseBytes,
            'urlOptions' => $this->urlOptions,
            'allowCrossOriginRedirects' => $this->allowCrossOriginRedirects,
            'totalDeadlineSeconds' => $this->totalDeadlineSeconds,
        ];
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return $this->__debugInfo();
    }

    /**
     * @return never
     *
     * @throws LogicException because headers can contain credentials
     */
    public function __serialize(): array
    {
        throw new LogicException('HTTP request options must not be serialized.');
    }
}
