<?php

declare(strict_types=1);

namespace Qiick\Outbound\Http;

use Closure;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Handler\CurlHandler;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use InvalidArgumentException;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Qiick\Outbound\Enums\OutboundTransportErrorKindEnum;
use Qiick\Outbound\Events\OutboundRequestBlockedEvent;
use Qiick\Outbound\Ssrf\AuthorizedDestination;
use Qiick\Outbound\Ssrf\RemoteUrlGuard;
use Qiick\Outbound\Ssrf\UnsafeUrlException;
use ReflectionObject;
use RuntimeException;

/**
 * Laravel HTTP client that SSRF-guards the URL, pins with CURLOPT_CONNECT_TO,
 * disables proxies, and never auto-follows redirects. Callers configure each
 * request through {@see OutboundRequest} only — they never receive a
 * PendingRequest. The client uses the injected HttpFactory only (apps should
 * bind a private Factory, not the shared Http facade factory). Transport
 * settings are re-applied by wrapping the curl handler; any caller/global
 * `handler` option is stripped.
 *
 * @api
 */
final class PinnedHttpClient
{
    private const STATUS_MOVED_PERMANENTLY = 301;

    private const STATUS_FOUND = 302;

    private const STATUS_SEE_OTHER = 303;

    private const STATUS_TEMPORARY_REDIRECT = 307;

    private const STATUS_PERMANENT_REDIRECT = 308;

    private const CURL_TIMEOUT_ERRNO = 28;

    private const CURL_DNS_ERRNO = 6;

    /** @var list<int> libcurl errno values for TLS verification or handshake failures. */
    private const CURLE_TLS_ERRNOS = [35, 51, 58, 59, 60, 77, 91];

    /** @var (Closure(): float)|null */
    private ?Closure $clock = null;

    private ?Closure $transferHandler = null;

    /**
     * @internal Resolve the production client from the container.
     *
     * @param  EgressProxy|null  $egressProxy  `outbound.http.egress_proxy`; null
     *                                         sends directly with every proxy off
     * @param  Dispatcher|null  $events  receives {@see OutboundRequestBlockedEvent}
     *                                   when the guard refuses a destination
     */
    public function __construct(
        private HttpFactory $http,
        private RemoteUrlGuard $guard,
        private OutboundHttpLimits $limits = new OutboundHttpLimits,
        private ?EgressProxy $egressProxy = null,
        private ?Dispatcher $events = null,
    ) {}

    /**
     * Creates an isolated client with deterministic clock or transfer fixtures.
     *
     * @internal Package tests only.
     *
     * @param  (Closure(): float)|null  $clock
     */
    public static function forTesting(
        HttpFactory $http,
        RemoteUrlGuard $guard,
        OutboundHttpLimits $limits = new OutboundHttpLimits,
        ?Closure $clock = null,
        ?callable $transferHandler = null,
        ?EgressProxy $egressProxy = null,
        ?Dispatcher $events = null,
    ): self {
        $client = new self($http, $guard, $limits, $egressProxy, $events);
        $client->clock = $clock;
        $client->transferHandler = $transferHandler === null ? null : $transferHandler(...);

        return $client;
    }

    /**
     * @param  callable(OutboundRequest): void  $configure
     * @param  (Closure(): void)|null  $beforeTransport  runs on every hop
     *                                                   after the guard
     *                                                   resolved the host,
     *                                                   right before the
     *                                                   request is handed to
     *                                                   the transport; what it
     *                                                   throws stops the send
     *
     * @throws UnsafeUrlException
     * @throws OutboundHttpException
     * @throws InvalidArgumentException
     */
    public function send(
        string $method,
        string $url,
        callable $configure,
        HttpRequestOptions $options = new HttpRequestOptions,
        ?Closure $beforeTransport = null,
    ): Response {
        $this->assertTimeoutBounds($options);

        $builder = new OutboundRequest;
        $builder->withHeaders($options->headers);
        $configure($builder);
        $snapshot = $builder->snapshot();

        $currentUrl = $url;
        $currentMethod = strtoupper($method);
        $includeBody = $snapshot['body'] !== null;
        $hops = 0;
        $deadlineAt = $this->now() + $this->limits->totalDeadlineSeconds;

        while (true) {
            $remaining = $deadlineAt - $this->now();

            if ($remaining < 1.0) {
                throw OutboundHttpException::forTransport(OutboundTransportErrorKindEnum::Timeout, 'Outbound request total deadline exceeded.');
            }

            try {
                $destination = $this->guard->authorize($currentUrl, $options->urlOptions);
            } catch (UnsafeUrlException $unsafeUrl) {
                // The host and the reason only: a path or a query can carry a token.
                $this->events?->dispatch(new OutboundRequestBlockedEvent((string) parse_url($currentUrl, PHP_URL_HOST), $unsafeUrl->getMessage()));

                throw $unsafeUrl;
            }

            if ($beforeTransport !== null) {
                $beforeTransport();
            }

            $hopTimeout = min($options->timeoutSeconds, max(1, (int) floor($remaining)));
            $hopConnect = min($options->connectTimeoutSeconds, $hopTimeout);

            $response = $this->dispatch(
                $currentMethod,
                $destination,
                $snapshot,
                $includeBody,
                $hopTimeout,
                $hopConnect,
                $options,
            );
            // Caller query values apply to the first hop only — never rewrite
            // subsequent redirect Locations / authorised URLs.
            $snapshot['query'] = [];

            $this->assertWithinSizeLimit($response, $options);

            if (! $this->shouldFollowRedirect($response, $options)) {
                return $response;
            }

            $hops = $hops + 1;

            if ($hops > $options->maxRedirects) {
                throw new OutboundHttpException('Redirect hop limit exceeded.');
            }

            [$currentUrl, $currentMethod, $snapshot, $includeBody] = $this->nextHop(
                $currentUrl,
                $currentMethod,
                $snapshot,
                $includeBody,
                $response,
                $options,
            );
        }
    }

    /**
     * Validate one redirect and return the state for the next hop. A redirect
     * that crosses origins drops credentials and body headers, then becomes
     * GET/HEAD: sending the original body there would leak it to a new host.
     *
     * @param  array{headers: array<string, string>, query: array<string, scalar|null>, body: array{type: 'raw', payload: string, contentType: ?string}|array{type: 'json'|'form', payload: array<string, mixed>, contentType: ?string}|array{type: 'multipart', payload: list<array<string, mixed>>, contentType: null}|null}  $snapshot
     * @return array{string, string, array{headers: array<string, string>, query: array<string, scalar|null>, body: array{type: 'raw', payload: string, contentType: ?string}|array{type: 'json'|'form', payload: array<string, mixed>, contentType: ?string}|array{type: 'multipart', payload: list<array<string, mixed>>, contentType: null}|null}, bool}
     *
     * @throws OutboundHttpException
     */
    private function nextHop(
        string $currentUrl,
        string $currentMethod,
        array $snapshot,
        bool $includeBody,
        Response $response,
        HttpRequestOptions $options,
    ): array {
        $status = $response->status();
        $nextUrl = $this->nextRedirectUrl($currentUrl, $response);
        $this->assertNoHttpsDowngrade($currentUrl, $nextUrl);

        if ($this->isCrossOrigin($currentUrl, $nextUrl)) {
            if (! $options->allowCrossOriginRedirects) {
                throw new OutboundHttpException('Cross-origin redirect is not allowed.');
            }

            if ($status === self::STATUS_TEMPORARY_REDIRECT || $status === self::STATUS_PERMANENT_REDIRECT) {
                throw new OutboundHttpException('Cross-origin 307/308 redirect is not allowed.');
            }

            $snapshot['headers'] = $this->onlyHeaders($snapshot['headers'], self::crossOriginSafeHeaders());
        }

        $nextMethod = $this->methodAfterRedirect($currentMethod, $status);

        if ($nextMethod === 'GET' || $nextMethod === 'HEAD') {
            $includeBody = false;
        }

        if (! $includeBody) {
            $snapshot['headers'] = $this->withoutHeaders($snapshot['headers'], self::bodyHeaders());
            $snapshot['body'] = null;
        }

        return [$nextUrl, $nextMethod, $snapshot, $includeBody];
    }

    /**
     * @param  array{headers: array<string, string>, query: array<string, scalar|null>, body: array{type: 'raw', payload: string, contentType: ?string}|array{type: 'json'|'form', payload: array<string, mixed>, contentType: ?string}|array{type: 'multipart', payload: list<array<string, mixed>>, contentType: null}|null}  $snapshot
     *
     * @throws OutboundHttpException
     */
    private function dispatch(
        string $method,
        AuthorizedDestination $destination,
        array $snapshot,
        bool $includeBody,
        int $timeoutSeconds,
        int $connectTimeoutSeconds,
        HttpRequestOptions $options,
    ): Response {
        $authorisedUrl = $this->urlWithQuery($destination->normalizedUrl, $snapshot['query']);

        $pending = $this->http
            ->withHeaders($snapshot['headers'])
            ->timeout($timeoutSeconds)
            ->connectTimeout($connectTimeoutSeconds)
            ->withOptions($this->transportOptions($destination));

        // Guzzle 7 honours a request-level `handler` from factory globalOptions
        // before our curl wrap runs — strip it so setHandler wins on both majors.
        $this->stripRequestHandlerOption($pending);

        $pending->setHandler($this->enforcingHandler(
            $authorisedUrl,
            $destination,
            $options,
            $timeoutSeconds,
            $connectTimeoutSeconds,
        ));

        $sendOptions = [];

        if ($includeBody && $snapshot['body'] !== null) {
            [$pending, $sendOptions] = $this->applyBody($pending, $snapshot['body']);
        }

        // The client's own refusals thrown inside the handler stack (a body
        // over max_response_bytes, which a receiver can provoke) are created
        // again here, as a local value, never passed on: a trace from inside
        // carries the frames' arguments, which hold the egress proxy URL with
        // its credentials. None of them carries a transport error kind.
        try {
            return $pending->send($method, $authorisedUrl, $sendOptions);
        } catch (OutboundHttpException $exception) {
            throw new OutboundHttpException($exception->getMessage());
        } catch (ConnectionException|GuzzleException|InvalidArgumentException $exception) {
            for ($previous = $exception->getPrevious(); $previous !== null; $previous = $previous->getPrevious()) {
                if ($previous instanceof OutboundHttpException) {
                    throw new OutboundHttpException($previous->getMessage());
                }
            }

            $transportErrorKind = self::transportErrorKindOf($exception);

            // A fixed message per kind: the transport's own text names the
            // host, the pinned address and the URL.
            throw OutboundHttpException::forTransport(
                $transportErrorKind,
                match ($transportErrorKind) {
                    OutboundTransportErrorKindEnum::Timeout => 'Outbound request failed: timeout.',
                    OutboundTransportErrorKindEnum::Tls => 'Outbound request failed: TLS error.',
                    OutboundTransportErrorKindEnum::Dns => 'Outbound request failed: DNS error.',
                    OutboundTransportErrorKindEnum::Connection => 'Outbound request failed: connection error.',
                },
                new RuntimeException('Underlying transport error.'),
            );
        }
    }

    /**
     * The curl errno decides. Guzzle 7 and 8 both start the message with
     * "cURL error N:" (8 no longer has a handler context), and Laravel's
     * wrapper keeps that message. Anything without one (a reset socket, a
     * stray exception) is a connection error.
     */
    private static function transportErrorKindOf(\Throwable $exception): OutboundTransportErrorKindEnum
    {
        $curlErrno = null;

        for ($link = $exception; $link !== null && $curlErrno === null; $link = $link->getPrevious()) {
            if (preg_match('/^cURL error (\d+):/', $link->getMessage(), $errnoMatch) === 1) {
                $curlErrno = (int) $errnoMatch[1];
            }
        }

        // SSL connect, peer verification, client certificate, cipher, CA
        // certificate, CA bundle and certificate status.
        if (in_array($curlErrno, self::CURLE_TLS_ERRNOS, true)) {
            return OutboundTransportErrorKindEnum::Tls;
        }

        return match ($curlErrno) {
            self::CURL_TIMEOUT_ERRNO => OutboundTransportErrorKindEnum::Timeout,
            self::CURL_DNS_ERRNO => OutboundTransportErrorKindEnum::Dns,
            default => OutboundTransportErrorKindEnum::Connection,
        };
    }

    /**
     * The payload's type follows from `type`: OutboundRequest accepts only a
     * string for a raw body and an array for the others.
     *
     * @param  array{type: 'raw', payload: string, contentType: ?string}|array{type: 'json'|'form', payload: array<string, mixed>, contentType: ?string}|array{type: 'multipart', payload: list<array<string, mixed>>, contentType: null}  $body
     * @return array{0: PendingRequest, 1: array<string, mixed>}
     */
    private function applyBody(PendingRequest $pending, array $body): array
    {
        return match ($body['type']) {
            'raw' => [$pending->withBody($body['payload'], $body['contentType'] ?? 'application/octet-stream'), []],
            'json' => [$pending->asJson(), ['json' => $body['payload']]],
            'form' => [$pending->asForm(), ['form_params' => $body['payload']]],
            'multipart' => [$pending->asMultipart(), ['multipart' => $body['payload']]],
        };
    }

    /**
     * @param  array<string, scalar|null>  $query
     */
    private function urlWithQuery(string $url, array $query): string
    {
        if ($query === []) {
            return $url;
        }

        $uri = new Uri($url);

        foreach ($query as $key => $value) {
            $uri = Uri::withQueryValue(
                $uri,
                (string) $key,
                $value === null ? null : (string) $value,
            );
        }

        return (string) $uri;
    }

    /**
     * @return array<string, mixed>
     */
    private function transportOptions(AuthorizedDestination $destination): array
    {
        // allow_redirects must be false on the PendingRequest options so Guzzle's
        // RedirectMiddleware (wrapped outside our handler by HandlerStack::create)
        // does not follow Locations past the authorised URI check. Handler
        // re-asserts the same flags; item removals here are equivalent under tests.
        return [
            'allow_redirects' => false,
            'proxy' => '',
            'stream' => false,
            'verify' => true,
            'decode_content' => false,
            'curl' => $destination->guzzleCurlOptions()['curl'],
            'headers' => [
                'Accept-Encoding' => 'identity',
            ],
        ];
    }

    /**
     * @return array{on_headers: callable, progress: callable}
     */
    private function sizeLimitOptions(int $max): array
    {
        return [
            'on_headers' => static function (ResponseInterface $response) use ($max): void {
                $length = $response->getHeaderLine('Content-Length');

                if ($length !== '' && ctype_digit($length) && (int) $length > $max) {
                    throw new OutboundHttpException('Response exceeds max_response_bytes.');
                }
            },
            'progress' => static function (int|float $downloadTotal, int|float $downloadedBytes) use ($max): void {
                if ($downloadedBytes > $max || $downloadTotal > $max) {
                    throw new OutboundHttpException('Response exceeds max_response_bytes.');
                }
            },
        ];
    }

    /**
     * Innermost curl-handler wrap: re-asserts URI, pin, proxy, redirects, stream,
     * verify, and timeouts on every transfer.
     */

    /**
     * Remove a poisoned request-level handler inherited from factory globalOptions.
     *
     * Fail closed if Laravel renames/removes PendingRequest::$options — silent
     * skip would re-open the Guzzle 7 handler bypass.
     */
    private function stripRequestHandlerOption(object $pending): void
    {
        $reflection = new ReflectionObject($pending);

        if (! $reflection->hasProperty('options')) {
            throw new OutboundHttpException(
                'PendingRequest options property is missing; refusing to send without handler isolation.',
            );
        }

        $property = $reflection->getProperty('options');
        $options = $property->getValue($pending);

        if (! is_array($options)) {
            throw new OutboundHttpException(
                'PendingRequest options property is not an array; refusing to send without handler isolation.',
            );
        }

        if (! array_key_exists('handler', $options)) {
            return;
        }

        unset($options['handler']);
        $property->setValue($pending, $options);
    }

    private function enforcingHandler(
        string $authorisedUrl,
        AuthorizedDestination $destination,
        HttpRequestOptions $options,
        int $timeoutSeconds,
        int $connectTimeoutSeconds,
    ): callable {
        $inner = $this->transferHandler ?? new CurlHandler;

        return function (RequestInterface $request, array $requestOptions) use (
            $inner,
            $authorisedUrl,
            $destination,
            $options,
            $timeoutSeconds,
            $connectTimeoutSeconds,
        ) {
            if ((string) $request->getUri() !== $authorisedUrl) {
                throw new OutboundHttpException('Request URI was altered after authorisation.');
            }

            unset($requestOptions['handler']);

            $requestOptions['allow_redirects'] = false;
            // The deployment's egress proxy or none; never the caller's or the
            // environment's.
            $requestOptions['proxy'] = $this->egressProxy?->url() ?? '';
            $requestOptions['stream'] = false;
            $requestOptions['verify'] = true;
            $requestOptions['decode_content'] = false;
            $requestOptions['timeout'] = $timeoutSeconds;
            $requestOptions['connect_timeout'] = $connectTimeoutSeconds;

            $curl = is_array($requestOptions['curl'] ?? null) ? $requestOptions['curl'] : [];
            unset($curl[CURLOPT_PROXY], $curl[CURLOPT_NOPROXY], $curl[CURLOPT_HTTPPROXYTUNNEL]);
            $curl[CURLOPT_CONNECT_TO] = [$destination->curlConnectToEntry];

            if ($this->egressProxy !== null) {
                // Tunnel even plain http: the proxy then receives `CONNECT` to
                // the address the guard pinned, never a URL or a name to resolve.
                $curl[CURLOPT_HTTPPROXYTUNNEL] = true;
            }
            $requestOptions['curl'] = $curl;

            $request = $request->withHeader('Accept-Encoding', 'identity');

            if ($options->maxResponseBytes !== null) {
                $requestOptions = [...$requestOptions, ...$this->sizeLimitOptions($options->maxResponseBytes)];
            }

            return $inner($request, $requestOptions);
        };
    }

    private function shouldFollowRedirect(Response $response, HttpRequestOptions $options): bool
    {
        if (! $options->followRedirects || $options->maxRedirects < 1) {
            return false;
        }

        return in_array($response->status(), self::followStatuses(), true);
    }

    /**
     * @throws OutboundHttpException
     */
    private function nextRedirectUrl(string $currentUrl, Response $response): string
    {
        $location = trim($response->header('Location'));

        if ($location === '') {
            throw new OutboundHttpException('Redirect response is missing a Location header.');
        }

        try {
            $resolved = (string) UriResolver::resolve(new Uri($currentUrl), new Uri($location));
        } catch (InvalidArgumentException) {
            throw new OutboundHttpException('Redirect Location is not a valid URI.', previous: new RuntimeException('Invalid redirect URI.'));
        }

        $parts = parse_url($resolved);

        // UriResolver emits absolute URLs; parse_url does not return false for them.
        if ($parts === false || ! isset($parts['scheme'], $parts['host'])) {
            throw new OutboundHttpException('Redirect Location is not an absolute http(s) URL.');
        }

        $scheme = strtolower((string) $parts['scheme']);

        if (! in_array($scheme, ['http', 'https'], true)) {
            throw new OutboundHttpException('Redirect Location scheme is not allowed.');
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            throw new OutboundHttpException('Redirect Location must not contain credentials.');
        }

        return $resolved;
    }

    /**
     * @throws OutboundHttpException
     */
    private function assertNoHttpsDowngrade(string $fromUrl, string $toUrl): void
    {
        $fromScheme = strtolower((string) (parse_url($fromUrl, PHP_URL_SCHEME) ?? ''));
        $toScheme = strtolower((string) (parse_url($toUrl, PHP_URL_SCHEME) ?? ''));

        if ($fromScheme === 'https' && $toScheme === 'http') {
            throw new OutboundHttpException('HTTPS to HTTP redirect downgrade is not allowed.');
        }
    }

    private function isCrossOrigin(string $fromUrl, string $toUrl): bool
    {
        return $this->originKey($fromUrl) !== $this->originKey($toUrl);
    }

    private function originKey(string $url): string
    {
        $parts = parse_url($url) ?: [];
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));
        $port = $parts['port'] ?? ($scheme === 'https' ? 443 : 80);

        return sprintf('%s://%s:%d', $scheme, $host, $port);
    }

    /**
     * @param  array<string, string>  $headers
     * @param  list<string>  $names
     * @return array<string, string>
     */
    private function withoutHeaders(array $headers, array $names): array
    {
        $filtered = [];

        foreach ($headers as $name => $value) {
            foreach ($names as $drop) {
                if (strcasecmp($name, $drop) === 0) {
                    continue 2;
                }
            }

            $filtered[$name] = $value;
        }

        return $filtered;
    }

    /**
     * @param  array<string, string>  $headers
     * @param  list<string>  $names
     * @return array<string, string>
     */
    private function onlyHeaders(array $headers, array $names): array
    {
        $filtered = [];

        foreach ($headers as $name => $value) {
            foreach ($names as $keep) {
                if (strcasecmp($name, $keep) === 0) {
                    $filtered[$name] = $value;

                    continue 2;
                }
            }
        }

        return $filtered;
    }

    private function methodAfterRedirect(string $method, int $status): string
    {
        // Method is already uppercased at the start of send().
        $method = strtoupper($method);

        if ($status === 303) {
            return $method === 'HEAD' ? 'HEAD' : 'GET';
        }

        if ($status === 301 || $status === 302) {
            if ($method !== 'GET' && $method !== 'HEAD') {
                return 'GET';
            }
        }

        return $method;
    }

    /**
     * @throws OutboundHttpException
     */
    private function assertWithinSizeLimit(Response $response, HttpRequestOptions $options): void
    {
        if ($options->maxResponseBytes === null) {
            return;
        }

        if (strlen($response->body()) > $options->maxResponseBytes) {
            throw new OutboundHttpException('Response exceeds max_response_bytes.');
        }
    }

    /**
     * @throws InvalidArgumentException
     */
    private function assertTimeoutBounds(HttpRequestOptions $options): void
    {
        if ($options->timeoutSeconds < 1 || $options->connectTimeoutSeconds < 1) {
            throw new InvalidArgumentException('Outbound timeouts must be at least 1 second.');
        }

        if ($this->limits->totalDeadlineSeconds < 1) {
            throw new InvalidArgumentException('Outbound total deadline must be at least 1 second.');
        }

        if ($options->timeoutSeconds > $this->limits->maxTimeoutSeconds) {
            throw new InvalidArgumentException('Outbound timeout exceeds configured max_timeout_seconds.');
        }

        if ($options->connectTimeoutSeconds > $this->limits->maxConnectTimeoutSeconds) {
            throw new InvalidArgumentException('Outbound connect timeout exceeds configured max_connect_timeout_seconds.');
        }
    }

    private function now(): float
    {
        return $this->clock === null ? microtime(true) : ($this->clock)();
    }

    /**
     * Redirect statuses the client may follow. Methods rather than constants,
     * like the header lists below: a constant's lines have no coverage, so
     * mutation testing could not check that each entry is needed.
     *
     * @return list<int>
     */
    private static function followStatuses(): array
    {
        return [
            self::STATUS_MOVED_PERMANENTLY,
            self::STATUS_FOUND,
            self::STATUS_SEE_OTHER,
            self::STATUS_TEMPORARY_REDIRECT,
            self::STATUS_PERMANENT_REDIRECT,
        ];
    }

    /**
     * Headers forwarded on an opted-in cross-origin hop (body usually dropped).
     *
     * @return list<string>
     */
    private static function crossOriginSafeHeaders(): array
    {
        return ['Accept', 'Accept-Language', 'User-Agent', 'Content-Type'];
    }

    /**
     * @return list<string>
     */
    private static function bodyHeaders(): array
    {
        return ['Content-Type', 'Content-Length'];
    }
}
