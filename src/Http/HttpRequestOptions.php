<?php

declare(strict_types=1);

namespace Qiick\Outbound\Http;

use Error;
use Qiick\Outbound\Ssrf\UrlGuardOptions;
use SensitiveParameterValue;

/**
 * Per-call options for {@see PinnedHttpClient}. A timeout or size left null
 * uses the client's default, which comes from `outbound.http` for the Laravel
 * binding.
 *
 * Timeouts must be ≥ 1 second, and timeouts and the response size ≤ the
 * config-owned {@see OutboundHttpLimits} ceilings. The total redirect-chain
 * deadline is never raisable from per-call options.
 *
 * @property-read array<string, string> $headers
 *
 * @api
 */
final readonly class HttpRequestOptions
{
    /** @var SensitiveParameterValue<array<string, string>> */
    private SensitiveParameterValue $headers;

    /**
     * @param  array<string, string>  $headers
     */
    public function __construct(
        public ?int $timeoutSeconds = null,
        public ?int $connectTimeoutSeconds = null,
        public bool $followRedirects = false,
        public int $maxRedirects = 0,
        public ?int $maxResponseBytes = null,
        #[\SensitiveParameter] array $headers = [],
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
    ) {
        $this->headers = new SensitiveParameterValue($headers);
    }

    /**
     * Keep explicit property reads while keeping wire headers out of dumps.
     *
     * @return array<string, string>
     */
    public function __get(string $name): array
    {
        if ($name !== 'headers') {
            throw new Error('Undefined property '.self::class.'::$'.$name);
        }

        return $this->headers->getValue();
    }

    public function __isset(string $name): bool
    {
        return $name === 'headers';
    }
}
