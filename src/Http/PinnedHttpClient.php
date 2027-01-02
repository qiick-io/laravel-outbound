<?php

declare(strict_types=1);

namespace Qiick\Outbound\Http;

use Closure;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Exception\TransferException;
use GuzzleHttp\Handler\CurlHandler;
use GuzzleHttp\Promise\Create as PromiseCreate;
use GuzzleHttp\Promise\PromiseInterface;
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
use Psr\Http\Message\UriInterface;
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
 * `handler` option is stripped, and of the factory's curl options only TCP
 * tuning ({@see keptCurlOptions()}) is kept.
 *
 * @api
 */
final class PinnedHttpClient
{
    private const NANOSECONDS_PER_SECOND = 1_000_000_000;

    /** libcurl treats a sub-millisecond timeout rounded to zero as unlimited. */
    private const MINIMUM_TRANSPORT_SECONDS = 0.001;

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
        #[\SensitiveParameter] private HttpRequestOptions $defaultOptions = new HttpRequestOptions,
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
        #[\SensitiveParameter] string $url,
        #[\SensitiveParameter] callable $configure,
        #[\SensitiveParameter] ?HttpRequestOptions $options = null,
        #[\SensitiveParameter] ?Closure $beforeTransport = null,
    ): Response {
        $options ??= $this->defaultOptions;
        $timeoutSeconds = $options->timeoutSeconds ?? $this->defaultOptions->timeoutSeconds ?? self::fallbackLimits()['timeoutSeconds'];
        $connectTimeoutSeconds = $options->connectTimeoutSeconds ?? $this->defaultOptions->connectTimeoutSeconds ?? self::fallbackLimits()['connectTimeoutSeconds'];
        $this->assertTimeoutBounds($timeoutSeconds, $connectTimeoutSeconds);
        $maxResponseBytes = $this->maxResponseBytesFor($options);

        $builder = new OutboundRequest;
        $builder->withHeaders($options->headers);
        $configure($builder);
        $snapshot = $builder->snapshot();

        $currentUrl = $url;
        $currentMethod = strtoupper($method);
        $includeBody = $snapshot['body'] !== null;
        $hops = 0;
        $hasLookupDeadline = $options->totalDeadlineSeconds !== null;
        $deadlineAt = $this->now() + min($options->totalDeadlineSeconds ?? $this->limits->totalDeadlineSeconds, $this->limits->totalDeadlineSeconds);

        while (true) {
            $remaining = $this->remainingTime($deadlineAt, $hasLookupDeadline ? self::MINIMUM_TRANSPORT_SECONDS : 1.0);

            try {
                $destination = $this->guard->authorizeWithin($currentUrl, $options->urlOptions, $hasLookupDeadline ? $remaining : null);
            } catch (UnsafeUrlException $unsafeUrl) {
                $this->remainingTime($deadlineAt, self::MINIMUM_TRANSPORT_SECONDS);
                // The host and the reason only: a path or a query can carry a token.
                $this->events?->dispatch(new OutboundRequestBlockedEvent(RemoteUrlGuard::parseUrlBytes($currentUrl)['host'] ?? '', $unsafeUrl->getMessage()));

                throw $unsafeUrl;
            }

            if ($beforeTransport !== null) {
                $beforeTransport();
            }

            $remaining = $this->remainingTime($deadlineAt, self::MINIMUM_TRANSPORT_SECONDS);
            $wholeSeconds = floor($remaining);
            $hopTimeout = min($timeoutSeconds, $remaining === $wholeSeconds || (! $hasLookupDeadline && $remaining >= 1.0) ? (int) $wholeSeconds : $remaining);
            $hopConnect = min($connectTimeoutSeconds, $hopTimeout);

            $response = $this->dispatch(
                $currentMethod,
                $destination,
                $snapshot,
                $includeBody,
                $hopTimeout,
                $hopConnect,
                $maxResponseBytes,
            );
            // Caller query values apply to the first hop only — never rewrite
            // subsequent redirect Locations / authorised URLs.
            $snapshot['query'] = [];

            $this->assertWithinSizeLimit($response, $maxResponseBytes);

            if (! $this->shouldFollowRedirect($response, $options)) {
                return $response;
            }

            $hops = $hops + 1;

            if ($hops > $options->maxRedirects) {
                throw new OutboundHttpException('Redirect hop limit exceeded.');
            }

            [$currentUrl, $currentMethod, $snapshot, $includeBody] = $this->nextHop(
                $destination,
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
        #[\SensitiveParameter] AuthorizedDestination $destination,
        string $currentMethod,
        #[\SensitiveParameter] array $snapshot,
        bool $includeBody,
        #[\SensitiveParameter] Response $response,
        #[\SensitiveParameter] HttpRequestOptions $options,
    ): array {
        $status = $response->status();
        $currentUri = new Uri($destination->normalizedUrl);
        $nextUri = $this->nextRedirectUri($currentUri, $response);
        $currentScheme = $currentUri->getScheme();
        $nextScheme = $nextUri->getScheme();

        if ($currentScheme === 'https' && $nextScheme === 'http') {
            throw new OutboundHttpException('HTTPS to HTTP redirect downgrade is not allowed.');
        }

        $isCrossOrigin = $currentScheme !== $nextScheme
            || $currentUri->getPort() !== $nextUri->getPort()
            || $destination->host !== $this->guard->hostForComparison($nextUri->getHost());

        if ($isCrossOrigin) {
            if (! $options->allowCrossOriginRedirects) {
                throw new OutboundHttpException('Cross-origin redirect is not allowed.');
            }

            if ($status === 307 || $status === 308) {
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

        return [(string) $nextUri, $nextMethod, $snapshot, $includeBody];
    }

    /**
     * @param  array{headers: array<string, string>, query: array<string, scalar|null>, body: array{type: 'raw', payload: string, contentType: ?string}|array{type: 'json'|'form', payload: array<string, mixed>, contentType: ?string}|array{type: 'multipart', payload: list<array<string, mixed>>, contentType: null}|null}  $snapshot
     *
     * @throws OutboundHttpException
     */
    private function dispatch(
        string $method,
        #[\SensitiveParameter] AuthorizedDestination $destination,
        #[\SensitiveParameter] array $snapshot,
        bool $includeBody,
        int|float $timeoutSeconds,
        int|float $connectTimeoutSeconds,
        int $maxResponseBytes,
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
            $maxResponseBytes,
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

        return match ($curlErrno) {
            28 => OutboundTransportErrorKindEnum::Timeout,
            6 => OutboundTransportErrorKindEnum::Dns,
            // SSL connect, peer verification, client certificate, cipher, CA
            // certificate, CA bundle, certificate status.
            35, 51, 58, 59, 60, 77, 91 => OutboundTransportErrorKindEnum::Tls,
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
    private function applyBody(#[\SensitiveParameter] PendingRequest $pending, #[\SensitiveParameter] array $body): array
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
    private function urlWithQuery(#[\SensitiveParameter] string $url, #[\SensitiveParameter] array $query): string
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
    private function transportOptions(#[\SensitiveParameter] AuthorizedDestination $destination): array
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
        #[\SensitiveParameter] string $authorisedUrl,
        #[\SensitiveParameter] AuthorizedDestination $destination,
        int $maxResponseBytes,
        int|float $timeoutSeconds,
        int|float $connectTimeoutSeconds,
    ): callable {
        $inner = $this->transferHandler ?? new CurlHandler;

        return function (#[\SensitiveParameter] RequestInterface $request, #[\SensitiveParameter] array $requestOptions) use (
            $inner,
            $authorisedUrl,
            $destination,
            $maxResponseBytes,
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

            // Curl options from the injected factory override Guzzle's own
            // (redirects, protocols, resolving, timeouts, proxy, TLS), so only
            // the TCP tuning options pass; the package sets everything else.
            $curl = array_intersect_key(
                is_array($requestOptions['curl'] ?? null) ? $requestOptions['curl'] : [],
                array_flip(self::keptCurlOptions()),
            );
            $curl[CURLOPT_CONNECT_TO] = [$destination->curlConnectToEntry];

            if ($this->egressProxy !== null) {
                // Tunnel even plain http: the proxy then receives `CONNECT` to
                // the address the guard pinned, never a URL or a name to resolve.
                $curl[CURLOPT_HTTPPROXYTUNNEL] = true;
            }
            $requestOptions['curl'] = $curl;

            $request = $request->withHeader('Accept-Encoding', 'identity');

            return PromiseCreate::promiseFor($inner($request, [...$requestOptions, ...$this->sizeLimitOptions($maxResponseBytes)]))->otherwise(
                static fn (#[\SensitiveParameter] mixed $reason): PromiseInterface => PromiseCreate::rejectionFor(self::withoutResponse($reason, $request)),
            );
        };
    }

    /**
     * A transfer that fails after a 4xx/5xx status line carries that response,
     * and Laravel would throw it on as a RequestException that quotes the
     * body. Keep only the transport message and the cause.
     */
    private static function withoutResponse(#[\SensitiveParameter] mixed $reason, #[\SensitiveParameter] RequestInterface $request): mixed
    {
        return $reason instanceof TransferException
            ? new ConnectException($reason->getMessage(), $request, previous: $reason->getPrevious())
            : $reason;
    }

    private function shouldFollowRedirect(#[\SensitiveParameter] Response $response, #[\SensitiveParameter] HttpRequestOptions $options): bool
    {
        if (! $options->followRedirects || $options->maxRedirects < 1) {
            return false;
        }

        return in_array($response->status(), self::followStatuses(), true);
    }

    /**
     * @throws OutboundHttpException
     */
    private function nextRedirectUri(#[\SensitiveParameter] UriInterface $currentUri, #[\SensitiveParameter] Response $response): UriInterface
    {
        $location = trim($response->header('Location'));

        if ($location === '') {
            throw new OutboundHttpException('Redirect response is missing a Location header.');
        }

        try {
            $resolved = UriResolver::resolve($currentUri, new Uri($location));
        } catch (InvalidArgumentException) {
            throw new OutboundHttpException('Redirect Location is not a valid URI.', previous: new RuntimeException('Invalid redirect URI.'));
        }

        if ($resolved->getScheme() === '' || $resolved->getHost() === '') {
            throw new OutboundHttpException('Redirect Location is not an absolute http(s) URL.');
        }

        if (! in_array($resolved->getScheme(), ['http', 'https'], true)) {
            throw new OutboundHttpException('Redirect Location scheme is not allowed.');
        }

        if ($resolved->getUserInfo() !== '') {
            throw new OutboundHttpException('Redirect Location must not contain credentials.');
        }

        return $resolved;
    }

    /**
     * @param  array<string, string>  $headers
     * @param  list<string>  $names
     * @return array<string, string>
     */
    private function withoutHeaders(#[\SensitiveParameter] array $headers, array $names): array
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
    private function onlyHeaders(#[\SensitiveParameter] array $headers, array $names): array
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
    private function assertWithinSizeLimit(#[\SensitiveParameter] Response $response, int $maxResponseBytes): void
    {
        if (strlen($response->body()) > $maxResponseBytes) {
            throw new OutboundHttpException('Response exceeds max_response_bytes.');
        }
    }

    /**
     * @throws InvalidArgumentException
     */
    private function maxResponseBytesFor(#[\SensitiveParameter] HttpRequestOptions $options): int
    {
        $ceiling = $this->limits->maxResponseBytes ?? PHP_INT_MAX;

        if ($options->maxResponseBytes > $ceiling) {
            throw new InvalidArgumentException('Outbound response limit exceeds configured max_response_bytes.');
        }

        return $options->maxResponseBytes ?? min($this->defaultOptions->maxResponseBytes ?? self::fallbackLimits()['maxResponseBytes'], $ceiling);
    }

    /**
     * @throws InvalidArgumentException
     */
    private function assertTimeoutBounds(int $timeoutSeconds, int $connectTimeoutSeconds): void
    {
        if ($timeoutSeconds < 1 || $connectTimeoutSeconds < 1) {
            throw new InvalidArgumentException('Outbound timeouts must be at least 1 second.');
        }

        if ($this->limits->totalDeadlineSeconds < 1) {
            throw new InvalidArgumentException('Outbound total deadline must be at least 1 second.');
        }

        if ($timeoutSeconds > $this->limits->maxTimeoutSeconds) {
            throw new InvalidArgumentException('Outbound timeout exceeds configured max_timeout_seconds.');
        }

        if ($connectTimeoutSeconds > $this->limits->maxConnectTimeoutSeconds) {
            throw new InvalidArgumentException('Outbound connect timeout exceeds configured max_connect_timeout_seconds.');
        }
    }

    private function now(): float
    {
        return $this->clock === null ? hrtime(true) / self::NANOSECONDS_PER_SECOND : ($this->clock)();
    }

    private function remainingTime(float $deadlineAt, float $minimumSeconds): float
    {
        $remaining = $deadlineAt - $this->now();

        if ($remaining < $minimumSeconds) {
            throw OutboundHttpException::forTransport(OutboundTransportErrorKindEnum::Timeout, 'Outbound request total deadline exceeded.');
        }

        return $remaining;
    }

    /**
     * Used when neither the call nor the client's default options name a value.
     *
     * @return array{timeoutSeconds: int, connectTimeoutSeconds: int, maxResponseBytes: int}
     */
    private static function fallbackLimits(): array
    {
        return ['timeoutSeconds' => 5, 'connectTimeoutSeconds' => 3, 'maxResponseBytes' => 1_048_576];
    }

    /**
     * The curl options an injected factory may set: TCP tuning that cannot
     * change where, how long or over what a request goes.
     *
     * @return list<int>
     */
    private static function keptCurlOptions(): array
    {
        return [CURLOPT_TCP_NODELAY, CURLOPT_TCP_KEEPALIVE, CURLOPT_TCP_KEEPIDLE, CURLOPT_TCP_KEEPINTVL];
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
        return [301, 302, 303, 307, 308];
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
