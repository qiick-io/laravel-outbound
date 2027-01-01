<?php

declare(strict_types=1);

namespace Qiick\Outbound\Ssrf;

use GuzzleHttp\Psr7\Uri;
use Qiick\Outbound\Contracts\HostResolverContract;
use Qiick\Outbound\Contracts\MetadataPolicyContract;
use Qiick\Outbound\Enums\OutboundTransportErrorKindEnum;
use Qiick\Outbound\Http\OutboundHttpException;
use Symfony\Component\HttpFoundation\IpUtils;

/**
 * Canonical SSRF guard for every server-side fetch of a user- or config-supplied
 * URL. Superset of signaculum WebhookUrlGuardService and oidc RemoteUrlGuardService.
 *
 * Checks run from the URL shape to the resolved addresses, so a malformed or
 * credential-bearing URL is refused before any host or DNS lookup. Every
 * authorised destination returns exactly one pin for CURLOPT_CONNECT_TO.
 *
 * @api
 */
final class RemoteUrlGuard
{
    /** The longest URL accepted, in bytes: longer ones are refused before parsing. */
    private const MAX_URL_LENGTH = 2048;

    private const HTTPS_PORT = 443;

    private const HTTP_PORT = 80;

    /** @internal Resolve the production service from the container. */
    public function __construct(
        private HostResolverContract $hostResolver,
        private bool $allowPrivateHosts = false,
        private bool $httpsOnly = false,
        private ?MetadataPolicyContract $metadataPolicy = null,
    ) {}

    /**
     * @throws UnsafeUrlException
     */
    public function authorize(#[\SensitiveParameter] string $url, UrlGuardOptions $options = new UrlGuardOptions): AuthorizedDestination
    {
        return $this->authorizeWithin($url, $options, null);
    }

    /**
     * @throws UnsafeUrlException
     * @throws OutboundHttpException
     *
     * @internal For requests with a transport deadline.
     */
    public function authorizeWithin(#[\SensitiveParameter] string $url, UrlGuardOptions $options, ?float $lookupBudgetSeconds): AuthorizedDestination
    {
        // The guard's setting (ssrf.allow_private_hosts) is the ceiling: a call can only narrow it.
        $allowPrivate = $this->allowPrivateHosts && ($options->allowPrivateHosts ?? true);
        $parsed = $this->parsedUrl($url, $options->httpsOnly || $this->httpsOnly);
        $host = $this->normalizeHost($parsed['host']);
        // Build from the checked components so PSR-7 encoding and default
        // port removal cannot change which authority the guard evaluates.
        $normalizedUrl = (string) Uri::fromParts([
            ...$parsed,
            'host' => $this->formatCurlAddress($host),
            'path' => $parsed['path'] ?? '/',
        ]);

        $this->assertHostAndPortAllowed($host, $parsed['port'], $parsed['scheme'], $options);

        // A literal IP needs no DNS and is pinned to itself. The metadata and
        // blocked-address checks still apply so an IPv6 literal cannot smuggle
        // a mapped private address past the name-based checks.
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            if ($this->isDisallowedAddress($host, $allowPrivate)) {
                throw new UnsafeUrlException('Host is not allowed.');
            }

            return $this->destination($normalizedUrl, $host, $parsed['port'], $host);
        }

        // Blocked names only when private hosts are off (oidc/signaculum): with
        // private on, `localhost` may resolve to loopback and be pinned.
        if (! $allowPrivate && $this->isBlockedHostName($host)) {
            throw new UnsafeUrlException('Host is not allowed.');
        }

        $addresses = $lookupBudgetSeconds !== null && $this->hostResolver instanceof DnsHostResolver
            ? $this->hostResolver->resolveWithin($host, $lookupBudgetSeconds)
            : $this->hostResolver->resolve($host);

        if ($addresses === null) {
            throw OutboundHttpException::forTransport(OutboundTransportErrorKindEnum::Timeout, 'Outbound request total deadline exceeded.');
        }

        $resolvedAddresses = $this->canonicalAddresses($addresses);

        if ($resolvedAddresses === []) {
            throw new UnsafeUrlException('Host could not be resolved.');
        }

        foreach ($resolvedAddresses as $address) {
            if ($this->isDisallowedAddress($address, $allowPrivate)) {
                throw new UnsafeUrlException('Host resolves to a disallowed address.');
            }
        }

        return $this->destination($normalizedUrl, $host, $parsed['port'], $this->preferredPinnedAddress($resolvedAddresses));
    }

    /**
     * Shape, credentials and scheme checks, in that order: a malformed URL is
     * reported as such before any host or policy check can read from it.
     *
     * @return array{host: string, port: int, scheme: string, path?: string, query?: string, fragment?: string}
     *
     * @throws UnsafeUrlException
     */
    private function parsedUrl(#[\SensitiveParameter] string $url, bool $httpsOnly): array
    {
        // parse_url replaces controls with underscores, and trim can hide them
        // entirely. Reject them before either operation alters the input.
        if (preg_match('/[\x00-\x1f\x7f]/', $url) === 1) {
            throw new UnsafeUrlException('URL is invalid.');
        }

        $trimmed = trim($url);

        if ($trimmed === '') {
            throw new UnsafeUrlException('URL is required.');
        }

        if (strlen($trimmed) > self::MAX_URL_LENGTH) {
            throw new UnsafeUrlException('URL is too long.');
        }

        $parts = self::parseUrlBytes($trimmed);

        if (! isset($parts['scheme'], $parts['host'])) {
            throw new UnsafeUrlException('URL is not absolute.');
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            throw new UnsafeUrlException('URL must not contain credentials.');
        }

        $scheme = strtolower($parts['scheme']);

        if ($httpsOnly) {
            if ($scheme !== 'https') {
                throw new UnsafeUrlException('Only https URLs are allowed.');
            }
        } elseif (! in_array($scheme, ['https', 'http'], true)) {
            throw new UnsafeUrlException('Only http and https URLs are allowed.');
        }

        $port = $parts['port'] ?? ($scheme === 'https' ? self::HTTPS_PORT : self::HTTP_PORT);

        if ($port === 0) {
            throw new UnsafeUrlException('URL is invalid.');
        }

        return [
            ...$parts,
            'host' => strtolower($parts['host']),
            'port' => $port,
            'scheme' => $scheme,
        ];
    }

    /**
     * Escape bytes before PHP's locale-dependent parser can replace them.
     * Escaping literal percent signs lets us recover the original components
     * without interpreting any percent escapes supplied in the URL.
     *
     * @internal Shared with the client for reporting the host of a refused URL.
     *
     * @return array{scheme?: string, host?: string, port?: int, user?: string, pass?: string, path?: string, query?: string, fragment?: string}|false
     */
    public static function parseUrlBytes(#[\SensitiveParameter] string $url): array|false
    {
        $encoded = preg_replace_callback('/[%\x80-\xff]+/', static fn (array $bytes): string => rawurlencode($bytes[0]), $url);
        $parts = parse_url($encoded ?? '');

        if ($parts === false) {
            return false;
        }

        foreach (['host', 'user', 'pass', 'path', 'query', 'fragment'] as $component) {
            if (isset($parts[$component])) {
                $parts[$component] = rawurldecode($parts[$component]);
            }
        }

        return $parts;
    }

    /**
     * @throws UnsafeUrlException
     */
    private function assertHostAndPortAllowed(string $host, int $port, string $scheme, UrlGuardOptions $options): void
    {
        if ($options->portPolicy !== null && ! $options->portPolicy->allows($port, $scheme)) {
            throw new UnsafeUrlException('Port is not allowed.');
        }

        if ($this->isMetadataHost($host) || $this->isAlwaysBlockedTransition($host)) {
            throw new UnsafeUrlException('Host is not allowed.');
        }

        if (! $options->enforceHostAllowlist) {
            return;
        }

        $allowed = array_map($this->hostForComparison(...), $options->hostAllowlist);

        if ($allowed === [] || ! in_array($host, $allowed, true)) {
            throw new UnsafeUrlException('Host is not on the allowlist.');
        }
    }

    /**
     * @return array{ok: true, destination: AuthorizedDestination}|array{ok: false, reason: string}
     */
    public function tryAuthorize(#[\SensitiveParameter] string $url, UrlGuardOptions $options = new UrlGuardOptions): array
    {
        try {
            return ['ok' => true, 'destination' => $this->authorize($url, $options)];
        } catch (UnsafeUrlException $exception) {
            return ['ok' => false, 'reason' => $exception->reason()];
        }
    }

    /**
     * Browser target the server never connects to. Check URL syntax, host
     * syntax and scheme: stops a hostile document from redirecting to
     * javascript: or plain http when httpsOnly is on, or to a host a browser
     * reads differently from PHP. The host allowlist and port policy of the
     * options apply to {@see authorize()} only.
     *
     * @throws UnsafeUrlException
     */
    public function assertBrowserUrlIsSafe(#[\SensitiveParameter] string $url, UrlGuardOptions $options = new UrlGuardOptions): void
    {
        // A browser never connects through this guard; only the shape and the
        // scheme matter, so a hostile document cannot redirect to javascript:
        // or to plain http when httpsOnly is on.
        $parsed = $this->parsedUrl($url, $options->httpsOnly || $this->httpsOnly);

        // PHP reads `evil.example\.good.example` as one host, a browser stops at the backslash: only a
        // host both read alike is safe to compare or to show.
        $this->normalizeHost($parsed['host']);
    }

    /**
     * Use the same host form for allowlists, redirect origins and connections.
     * An invalid host keeps its lowercased spelling, which cannot match a
     * canonical host. The destination guard still checks every redirect hop.
     *
     * @internal
     */
    public function hostForComparison(string $host): string
    {
        if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
            return self::canonicalIp($host);
        }

        try {
            return $this->normalizeHost(strtolower($host));
        } catch (UnsafeUrlException) {
            return strtolower($host);
        }
    }

    /**
     * @throws UnsafeUrlException
     */
    private function normalizeHost(string $host): string
    {
        // A bracket anywhere else is refused with the other characters below.
        if (str_starts_with($host, '[')) {
            $literal = $this->unwrapIpv6Literal($host);

            if ($literal === null) {
                throw new UnsafeUrlException('URL is invalid.');
            }

            return $literal;
        }

        $name = str_ends_with($host, '.') ? substr($host, 0, -1) : $host;

        if ($name === '') {
            throw new UnsafeUrlException('URL is invalid.');
        }

        $ipv4 = $this->readIpv4Address($name);

        if ($ipv4 !== null) {
            if ($this->isMetadataHost($ipv4)) {
                throw new UnsafeUrlException('Host is not allowed.');
            }

            // Non-dotted-decimal spellings and trailing-dot address hosts are
            // refused after the metadata check (oidc/signaculum behaviour).
            if ($ipv4 !== $host) {
                throw new UnsafeUrlException('URL is invalid.');
            }

            return $ipv4;
        }

        // Nontransitional UTS46: full-width digits/punctuation must not mint an
        // IP-like hostname (closed below). Underscores stay allowed (curl/S3).
        // The whole host, root dot included: stripping a dot before and
        // another after would read `example.test..` as `example.test`.
        $ascii = idn_to_ascii(
            $host,
            IDNA_NONTRANSITIONAL_TO_ASCII,
            INTL_IDNA_VARIANT_UTS46,
        );

        if ($ascii === false) {
            throw new UnsafeUrlException('URL is invalid.');
        }

        // One root dot, written or mapped from an ideographic full stop.
        if (str_ends_with($ascii, '.')) {
            $ascii = substr($ascii, 0, -1);
        }

        // Dot-separated labels of letters, digits, hyphens and underscores
        // (curl and S3 accept them), nothing else and never empty; an IP must
        // arrive as a URL IP literal, never through IDN mapping.
        if (preg_match('/^[a-z0-9_-]+(?:\.[a-z0-9_-]+)*$/D', $ascii) !== 1 || $this->readIpv4Address($ascii) !== null) {
            throw new UnsafeUrlException('URL is invalid.');
        }

        return $ascii;
    }

    private function isDisallowedAddress(string $address, bool $allowPrivate): bool
    {
        if ($this->isMetadataHost($address) || $this->isAlwaysBlockedTransition($address)) {
            return true;
        }

        if ($allowPrivate) {
            return false;
        }

        return $this->isBlockedAddress($address);
    }

    /**
     * IPv4 translation / NAT64 / 6to4 / Teredo: the whole prefix is rejected rather than the
     * embedded IPv4 address extracted and re-checked, so no decoding mistake
     * can let a private address through.
     * IpUtils matches IPv6 prefixes only against IPv6 addresses, so a name or
     * an IPv4 address never matches.
     */
    private function isAlwaysBlockedTransition(string $address): bool
    {
        return IpUtils::checkIp($address, self::alwaysBlockedTransitionNetworks());
    }

    /**
     * Every host and address reaching here is canonical (a lowercased name,
     * a dotted-decimal IPv4, an inet_ntop() IPv6), like the list entries.
     */
    private function isMetadataHost(string $host): bool
    {
        return in_array($this->comparableForm($host), [...self::metadataHosts(), ...$this->additionalMetadataHosts()], true);
    }

    /**
     * The policy's hosts in the form the guard compares: a canonical IP
     * address, or a lowercased name without its trailing dot.
     *
     * @return list<string>
     */
    private function additionalMetadataHosts(): array
    {
        return array_map(
            static fn (string $host): string => filter_var($host, FILTER_VALIDATE_IP) !== false ? self::canonicalIp($host) : rtrim(strtolower($host), '.'),
            $this->metadataPolicy?->additionalMetadataHosts() ?? [],
        );
    }

    /**
     * Curl / inet_aton(3) IPv4 reading: one to four parts in decimal, octal
     * (leading 0) or hex (0x), the last part filling the remaining bytes. Null
     * when the host is a name to both.
     */
    private function readIpv4Address(string $host): ?string
    {
        $parts = explode('.', $host);

        if (count($parts) > 4) {
            return null;
        }

        $last = $this->readIpv4Number(array_pop($parts));

        if ($last === null || $last >= 256 ** (4 - count($parts))) {
            return null;
        }

        $ipLong = $last;

        // Each leading part is one byte, from the most significant down.
        foreach ($parts as $position => $part) {
            $number = $this->readIpv4Number($part);

            if ($number === null || $number > 255) {
                return null;
            }

            $ipLong += $number * 256 ** (3 - $position);
        }

        return sprintf(
            '%d.%d.%d.%d',
            ($ipLong >> 24) & 0xFF,
            ($ipLong >> 16) & 0xFF,
            ($ipLong >> 8) & 0xFF,
            $ipLong & 0xFF,
        );
    }

    /**
     * An overlong part saturates intval() at PHP_INT_MAX, which the byte
     * limits in readIpv4Address() then refuse.
     */
    private function readIpv4Number(string $part): ?int
    {
        // intval() reads the `0x` prefix in base 16 and a leading 0 in base 8.
        $base = match (true) {
            preg_match('/^0x[0-9a-f]+$/', $part) === 1 => 16,
            preg_match('/^0[0-7]*$/', $part) === 1 => 8,
            preg_match('/^[1-9][0-9]*$/', $part) === 1 => 10,
            default => null,
        };

        return $base === null ? null : intval($part, $base);
    }

    private function unwrapIpv6Literal(string $host): ?string
    {
        if (preg_match('/^\[(.*)\]$/D', $host, $bracketed) !== 1) {
            return null;
        }

        // filter_var() also refuses a zone id (`fe80::1%eth0`).
        $literal = $bracketed[1];

        if (filter_var($literal, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false) {
            return null;
        }

        return self::canonicalIp($literal);
    }

    /**
     * The embedded IPv4 address of an IPv4-mapped (::ffff:0:0/96) or
     * IPv4-compatible (::/96) address, the form the lists judge it by;
     * anything else as it is. `::` and `::1` are compatible forms of 0.0.0.0
     * and 0.0.0.1, inside 0.0.0.0/8.
     */
    private function comparableForm(string $address): string
    {
        $packed = (string) @inet_pton($address);
        $prefix = substr($packed, 0, 12);

        if ($prefix !== str_repeat("\0", 10)."\xff\xff" && $prefix !== str_repeat("\0", 12)) {
            return $address;
        }

        return implode('.', array_map(ord(...), str_split(substr($packed, 12))));
    }

    /**
     * The resolver's answers that are IP addresses, in canonical form; the
     * pin is the first IPv4 one, so duplicates change nothing.
     *
     * @param  list<mixed>  $addresses
     * @return list<string>
     */
    private function canonicalAddresses(array $addresses): array
    {
        $canonical = [];

        foreach ($addresses as $address) {
            if (is_string($address) && filter_var($address, FILTER_VALIDATE_IP) !== false) {
                $canonical[] = self::canonicalIp($address);
            }
        }

        return $canonical;
    }

    /**
     * @param  non-empty-list<string>  $addresses
     */
    private function preferredPinnedAddress(array $addresses): string
    {
        foreach ($addresses as $address) {
            if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
                return $address;
            }
        }

        return $addresses[0];
    }

    private function isBlockedHostName(string $host): bool
    {
        return in_array($host, ['localhost', 'localhost.localdomain'], true)
            || str_ends_with($host, '.localhost')
            || str_ends_with($host, '.local')
            || str_ends_with($host, '.internal');
    }

    private function isBlockedAddress(string $address): bool
    {
        return IpUtils::checkIp($this->comparableForm($address), self::blockedNetworks());
    }

    /**
     * The canonical text of an address filter_var() already accepted.
     */
    private static function canonicalIp(string $address): string
    {
        // Both functions fail only on an address filter_var() refused, which
        // never reaches here; the address as given would then be the answer.
        return inet_ntop(inet_pton($address) ?: $address) ?: $address;
    }

    private function destination(#[\SensitiveParameter] string $url, string $host, int $port, string $pinnedAddress): AuthorizedDestination
    {
        $formatted = $this->formatCurlAddress($pinnedAddress);

        return new AuthorizedDestination(
            normalizedUrl: $url,
            host: $host,
            port: $port,
            pinnedAddress: $pinnedAddress,
            curlConnectToEntry: sprintf('::%s:%d', $formatted, $port),
        );
    }

    private function formatCurlAddress(string $address): string
    {
        if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
            return '['.$address.']';
        }

        return $address;
    }

    /**
     * Blocked when private hosts are not allowed.
     *
     * A method rather than a constant, like the lists below: a constant's
     * lines have no coverage, so mutation testing could not check that each
     * entry is needed.
     *
     * @return list<string>
     */
    private static function blockedNetworks(): array
    {
        return [
            '0.0.0.0/8',
            '10.0.0.0/8',
            '100.64.0.0/10',
            '127.0.0.0/8',
            '169.254.0.0/16',
            '172.16.0.0/12',
            '192.0.0.0/24',
            '192.0.2.0/24',
            '192.88.99.0/24', // deprecated 6to4 relay anycast
            '192.168.0.0/16',
            '198.18.0.0/15',
            '198.51.100.0/24',
            '203.0.113.0/24',
            '224.0.0.0/4',
            '240.0.0.0/4',
            '100::/64', // discard-only
            '2001:2::/48', // benchmarking
            '2001:10::/28', // deprecated ORCHID
            '3fff::/20', // documentation
            '5f00::/16', // SRv6 SIDs
            'fc00::/7',
            'fe80::/10',
            'fec0::/10', // site-local (deprecated RFC 3879); blocked when private off
            'ff00::/8',
            '2001:db8::/32',
        ];
    }

    /**
     * Always blocked, also with allowPrivateHosts. Values for IP entries are the
     * canonical inet_ntop(inet_pton()) form so isMetadataHost can compare after
     * canonicalisation.
     *
     * @return list<string>
     */
    private static function metadataHosts(): array
    {
        return [
            'metadata',
            'metadata.google.internal',
            '169.254.169.254', // EC2/GCP link-local metadata
            'fd00:ec2::254', // EC2 IPv6 metadata
            '100.100.100.200', // Alibaba Cloud metadata
            '192.0.0.192', // Oracle Cloud metadata
            'fd00:c1::a9fe:a9fe', // Oracle Cloud IPv6 metadata
            '169.254.42.42', // Scaleway metadata
            'fd00:42::42', // Scaleway IPv6 metadata
            '169.254.170.2', // AWS ECS task metadata
            '169.254.170.23', // AWS EKS pod IPv4 metadata
            'fd00:ec2::23', // AWS EKS pod IPv6 metadata
            'fd20:ce::254', // GCP IPv6 metadata
            '168.63.129.16', // Azure wireserver / platform DNS
        ];
    }

    /**
     * Transition prefixes always blocked (even when private hosts are allowed).
     *
     * @return list<string>
     */
    private static function alwaysBlockedTransitionNetworks(): array
    {
        return [
            '::ffff:0:0:0/96', // IPv4-translated IPv6 addresses (RFC 2765 §2.1)
            '64:ff9b::/96', // NAT64 well-known prefix (RFC 6052)
            '64:ff9b:1::/48', // local-use NAT64 (RFC 8215); always — embedded metadata via local gateway
            '2002::/16', // 6to4 (RFC 3056) — rejected outright
            '2001:0::/32', // Teredo (RFC 4380)
        ];
    }
}
