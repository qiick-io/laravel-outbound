<?php

declare(strict_types=1);

namespace Qiick\Outbound\Ssrf;

use Error;
use RuntimeException;
use SensitiveParameterValue;

/**
 * A URL the SSRF guard accepted, with the single address to pin via
 * CURLOPT_CONNECT_TO (never CURLOPT_RESOLVE alone).
 *
 * Environment HTTP(S) proxies (`http_proxy` / `HTTPS_PROXY` / `ALL_PROXY`) can
 * bypass CONNECT_TO pinning until `PinnedHttpClient` disables proxies on the
 * PendingRequest. Do not call guzzleCurlOptions() from a client that still
 * honours those proxies.
 *
 * @property-read string $normalizedUrl
 *
 * @api
 */
final readonly class AuthorizedDestination
{
    /** @var SensitiveParameterValue<string> */
    private SensitiveParameterValue $normalizedUrl;

    public function __construct(
        #[\SensitiveParameter] string $normalizedUrl,
        public string $host,
        public int $port,
        public string $pinnedAddress,
        public string $curlConnectToEntry,
    ) {
        $this->normalizedUrl = new SensitiveParameterValue($normalizedUrl);
    }

    /** The full URL is available to the transport through explicit property reads. */
    public function __get(string $name): string
    {
        if ($name !== 'normalizedUrl') {
            throw new Error('Undefined property '.self::class.'::$'.$name);
        }

        return $this->normalizedUrl->getValue();
    }

    public function __isset(string $name): bool
    {
        return $name === 'normalizedUrl';
    }

    /**
     * CONNECT_TO only — never CURLOPT_RESOLVE. Always disables transport redirects.
     *
     * @return array{allow_redirects: false, curl: array<int, mixed>}
     *
     * @throws RuntimeException when CURLOPT_CONNECT_TO is undefined (fail closed)
     */
    public function guzzleCurlOptions(): array
    {
        if (! defined('CURLOPT_CONNECT_TO')) {
            throw new RuntimeException('CURLOPT_CONNECT_TO is required for SSRF pinning.');
        }

        return [
            'allow_redirects' => false,
            'curl' => [
                CURLOPT_CONNECT_TO => [$this->curlConnectToEntry],
            ],
        ];
    }
}
