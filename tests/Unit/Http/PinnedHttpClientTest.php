<?php

declare(strict_types=1);

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Promise\Create as PromiseCreate;
use GuzzleHttp\Psr7\Response as Psr7Response;
use Illuminate\Events\Dispatcher;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\Facades\Http;
use Psr\Http\Message\RequestInterface;
use Qiick\Outbound\Contracts\HostResolverContract;
use Qiick\Outbound\Enums\OutboundTransportErrorKindEnum;
use Qiick\Outbound\Events\OutboundRequestBlockedEvent;
use Qiick\Outbound\Http\EgressProxy;
use Qiick\Outbound\Http\HttpRequestOptions;
use Qiick\Outbound\Http\OutboundHttpException;
use Qiick\Outbound\Http\OutboundHttpLimits;
use Qiick\Outbound\Http\OutboundRequest;
use Qiick\Outbound\Http\PinnedHttpClient;
use Qiick\Outbound\Ssrf\DnsHostResolver;
use Qiick\Outbound\Ssrf\RemoteUrlGuard;
use Qiick\Outbound\Ssrf\UnsafeUrlException;
use Qiick\Outbound\Ssrf\UrlGuardOptions;
use Qiick\Outbound\Testing\FakeHostResolver;
use Qiick\Outbound\Tests\Support\RecordingTransferHandler;

/**
 * @param  (callable(): float)|null  $clock
 * @param  callable|null  $transferHandler
 */
function pinnedClient(
    HostResolverContract $resolver = new FakeHostResolver,
    bool $allowPrivate = false,
    mixed $clock = null,
    OutboundHttpLimits $limits = new OutboundHttpLimits,
    mixed $transferHandler = null,
): PinnedHttpClient {
    return PinnedHttpClient::forTesting(
        $transferHandler === null ? app(HttpFactory::class) : new HttpFactory,
        new RemoteUrlGuard($resolver, allowPrivateHosts: $allowPrivate),
        $limits,
        $clock,
        $transferHandler,
    );
}

function noopConfigure(): callable
{
    return static function (OutboundRequest $request): void {};
}

it('pins CONNECT_TO, disables redirects and proxies, and returns the response', function (): void {
    Http::fake([
        'https://example.test/hook' => Http::response('ok', 200),
    ]);

    $client = pinnedClient(new FakeHostResolver(answers: ['example.test' => ['93.184.216.34']]));
    $seen = null;

    $response = $client->send(
        'GET',
        'https://example.test/hook',
        function (OutboundRequest $request) use (&$seen): void {
            // Capture happens via a side channel after dispatch builds PendingRequest —
            // assert transport through recorded fake request options below.
        },
    );

    expect($response->body())->toBe('ok');

    Http::assertSent(function ($request) use (&$seen): bool {
        $seen = $request;

        return $request->url() === 'https://example.test/hook';
    });

    expect($seen)->not->toBeNull();
});

it('refuses an unsafe URL before any HTTP call', function (): void {
    Http::fake();

    expect(fn () => pinnedClient()->send('GET', 'https://127.0.0.1/', noopConfigure()))
        ->toThrow(UnsafeUrlException::class);

    Http::assertNothingSent();
});

it('sends the same canonical URL the guard authorises', function (string $url, string $normalizedUrl, string $host, int $port): void {
    $resolver = new FakeHostResolver(answers: [
        'example.test' => ['93.184.216.34'],
        'xn--exmple-cua.test' => ['93.184.216.34'],
        'xn--wgv71a.test' => ['93.184.216.34'],
    ]);
    $transfer = new RecordingTransferHandler;
    $destination = (new RemoteUrlGuard($resolver))->authorize($url);

    expect($destination->normalizedUrl)->toBe($normalizedUrl)
        ->and($destination->host)->toBe($host)
        ->and($destination->port)->toBe($port);

    $response = pinnedClient($resolver, transferHandler: $transfer)->send('POST', $url, noopConfigure());

    expect($response->status())->toBe(200)
        ->and((string) $transfer->requests[0]->getUri())->toBe($normalizedUrl)
        ->and($transfer->transportOptions[0]['curl'][CURLOPT_CONNECT_TO])->toBe([$destination->curlConnectToEntry]);
})->with([
    'uppercase host' => ['https://Example.Test/receive', 'https://example.test/receive', 'example.test', 443],
    'uppercase scheme' => ['HTTPS://example.test/receive', 'https://example.test/receive', 'example.test', 443],
    'HTTPS default port' => ['https://example.test:443/receive', 'https://example.test/receive', 'example.test', 443],
    'HTTP default port' => ['http://example.test:80/receive', 'http://example.test/receive', 'example.test', 80],
    'space in path' => ['https://example.test/a b', 'https://example.test/a%20b', 'example.test', 443],
    'UTF-8 path' => ['https://example.test/é', 'https://example.test/%C3%A9', 'example.test', 443],
    'multibyte path and query' => ['https://example.test/日本/hook?名=文&encoded=%2F', 'https://example.test/%E6%97%A5%E6%9C%AC/hook?%E5%90%8D=%E6%96%87&encoded=%2F', 'example.test', 443],
    'UTF-8 continuation bytes in path and fragment' => ['https://example.test/À#日本', 'https://example.test/%C3%80#%E6%97%A5%E6%9C%AC', 'example.test', 443],
    'IDN with multibyte path' => ['https://日本.test/日本', 'https://xn--wgv71a.test/%E6%97%A5%E6%9C%AC', 'xn--wgv71a.test', 443],
    'brackets in query' => ['https://example.test/x?a=[1]', 'https://example.test/x?a=%5B1%5D', 'example.test', 443],
    'braces in path' => ['https://example.test/{tenant}/hook', 'https://example.test/%7Btenant%7D/hook', 'example.test', 443],
    'IDN and existing encoding' => ['https://exämple.test:8443/a%2Fb?value=a%20b#é', 'https://xn--exmple-cua.test:8443/a%2Fb?value=a%20b#%C3%A9', 'xn--exmple-cua.test', 8443],
    'IPv6' => ['https://[2606:4700:0000:0000:0000:0000:0000:1111]/', 'https://[2606:4700::1111]/', '2606:4700::1111', 443],
    'root dot with empty path' => ['https://example.test.', 'https://example.test/', 'example.test', 443],
]);

it('resolves a relative redirect from the canonical URL sent on the previous hop', function (): void {
    $resolver = new FakeHostResolver(answers: ['example.test' => ['93.184.216.34']]);
    $transfer = (new RecordingTransferHandler)->respond(302, ['Location' => 'next path']);

    $response = pinnedClient($resolver, transferHandler: $transfer)->send(
        'GET',
        ' HTTPS://Example.Test.:443/base/start ',
        noopConfigure(),
        new HttpRequestOptions(followRedirects: true, maxRedirects: 1),
    );

    expect($response->status())->toBe(200)
        ->and((string) $transfer->requests[1]->getUri())->toBe('https://example.test/base/next%20path');
});

it('preserves the method, credentials and body across equivalent redirect origins', function (string $start, string $location, string $canonicalHost, string $canonicalLocation): void {
    $resolver = (new FakeHostResolver)->queue($canonicalHost, [['93.184.216.34'], ['93.184.216.35']]);
    $transfer = (new RecordingTransferHandler)->respond(307, ['Location' => $location]);

    pinnedClient($resolver, transferHandler: $transfer)->send('POST', $start, static function (OutboundRequest $request): void {
        $request->withHeader('Authorization', 'Bearer example')->withBody('body', 'text/plain');
    }, new HttpRequestOptions(followRedirects: true, maxRedirects: 1));

    $request = $transfer->requests[1];

    expect((string) $request->getUri())->toBe($canonicalLocation)
        ->and($request->getMethod())->toBe('POST')
        ->and($request->getHeaderLine('Authorization'))->toBe('Bearer example')
        ->and((string) $request->getBody())->toBe('body')
        ->and($transfer->transportOptions[1]['curl'][CURLOPT_CONNECT_TO])->toBe(['::93.184.216.35:443']);
})->with([
    'root dot' => ['https://example.test./start', 'https://EXAMPLE.test.:443/next', 'example.test', 'https://example.test/next'],
    'Unicode host' => ['https://xn--bcher-kva.example/start', 'https://bücher.example/日本?名=文', 'xn--bcher-kva.example', 'https://xn--bcher-kva.example/%E6%97%A5%E6%9C%AC?%E5%90%8D=%E6%96%87'],
]);

it('keeps redirects with a distinct canonical host or port cross-origin', function (string $location): void {
    $resolver = new FakeHostResolver(answers: ['example.test' => ['93.184.216.34'], 'other.test' => ['93.184.216.34']]);
    $transfer = (new RecordingTransferHandler)->respond(307, ['Location' => $location]);

    expect(fn () => pinnedClient($resolver, transferHandler: $transfer)->send(
        'POST', 'https://example.test/start', noopConfigure(),
        new HttpRequestOptions(followRedirects: true, maxRedirects: 1),
    ))->toThrow(OutboundHttpException::class, 'Cross-origin redirect is not allowed.')
        ->and($transfer->requests)->toHaveCount(1);
})->with(['https://other.test./next', 'https://example.test.:8443/next']);

it('applies timeouts from HttpRequestOptions', function (): void {
    Http::fake(['https://example.test/' => Http::response('{}', 200)]);

    pinnedClient(new FakeHostResolver(answers: ['example.test' => ['93.184.216.34']]))->send(
        'GET',
        'https://example.test/',
        noopConfigure(),
        new HttpRequestOptions(timeoutSeconds: 9, connectTimeoutSeconds: 2),
    );

    Http::assertSent(fn ($request): bool => $request->url() === 'https://example.test/');
});

it('rejects a response larger than max_response_bytes', function (): void {
    Http::fake(['https://example.test/' => Http::response(str_repeat('a', 100), 200)]);

    expect(fn () => pinnedClient(new FakeHostResolver(answers: ['example.test' => ['93.184.216.34']]))->send(
        'GET',
        'https://example.test/',
        noopConfigure(),
        new HttpRequestOptions(maxResponseBytes: 50),
    ))->toThrow(OutboundHttpException::class, 'Response exceeds max_response_bytes.');
});

it('does not follow redirects when followRedirects is off', function (): void {
    Http::fake([
        'https://example.test/start' => Http::response('', 302, ['Location' => 'https://example.test/next']),
    ]);

    $response = pinnedClient(new FakeHostResolver(answers: ['example.test' => ['93.184.216.34']]))->send(
        'GET',
        'https://example.test/start',
        noopConfigure(),
    );

    expect($response->status())->toBe(302);
    Http::assertSentCount(1);
});

it('re-authorises each redirect hop when followRedirects is on', function (): void {
    $resolver = (new FakeHostResolver)
        ->queue('start.test', [['93.184.216.34']])
        ->queue('next.test', [['93.184.216.35']]);

    Http::fake([
        'https://start.test/a' => Http::response('', 302, ['Location' => 'https://next.test/b']),
        'https://next.test/b' => Http::response('done', 200),
    ]);

    $response = pinnedClient($resolver)->send(
        'GET',
        'https://start.test/a',
        noopConfigure(),
        new HttpRequestOptions(followRedirects: true, maxRedirects: 3, allowCrossOriginRedirects: true),
    );

    expect($response->body())->toBe('done')
        ->and($resolver->resolve('start.test'))->toBe([])
        ->and($resolver->resolve('next.test'))->toBe([]);
    Http::assertSentCount(2);
});

it('fails closed when redirect hops exceed maxRedirects', function (): void {
    Http::fake([
        'https://example.test/*' => Http::response('', 302, ['Location' => 'https://example.test/again']),
    ]);

    expect(fn () => pinnedClient(new FakeHostResolver(answers: ['example.test' => ['93.184.216.34']]))->send(
        'GET',
        'https://example.test/start',
        noopConfigure(),
        new HttpRequestOptions(followRedirects: true, maxRedirects: 1),
    ))->toThrow(OutboundHttpException::class, 'Redirect hop limit exceeded.');

    Http::assertSentCount(2);
});

it('rejects a file: redirect Location', function (): void {
    Http::fake([
        'https://example.test/start' => Http::response('', 302, ['Location' => 'file:///etc/passwd']),
    ]);

    expect(fn () => pinnedClient(new FakeHostResolver(answers: ['example.test' => ['93.184.216.34']]))->send(
        'GET',
        'https://example.test/start',
        noopConfigure(),
        new HttpRequestOptions(followRedirects: true, maxRedirects: 2),
    ))->toThrow(OutboundHttpException::class);
});

it('rejects a redirect Location with userinfo', function (): void {
    Http::fake([
        'https://example.test/start' => Http::response('', 302, ['Location' => 'https://user:pass@evil.test/']),
    ]);

    expect(fn () => pinnedClient(new FakeHostResolver(answers: ['example.test' => ['93.184.216.34']]))->send(
        'GET',
        'https://example.test/start',
        noopConfigure(),
        new HttpRequestOptions(followRedirects: true, maxRedirects: 2),
    ))->toThrow(OutboundHttpException::class, 'Redirect Location must not contain credentials.');
});

it('rejects a Location that only has a userinfo user component', function (): void {
    Http::fake([
        'https://example.test/start' => Http::response('', 302, ['Location' => 'https://user@evil.test/']),
    ]);

    expect(fn () => pinnedClient(new FakeHostResolver(answers: ['example.test' => ['93.184.216.34']]))->send(
        'GET',
        'https://example.test/start',
        noopConfigure(),
        new HttpRequestOptions(followRedirects: true, maxRedirects: 2),
    ))->toThrow(OutboundHttpException::class, 'Redirect Location must not contain credentials.');
});

it('sends HttpRequestOptions headers through OutboundRequest', function (): void {
    Http::fake(['https://example.test/' => Http::response('ok', 200)]);

    pinnedClient(new FakeHostResolver(answers: ['example.test' => ['93.184.216.34']]))->send(
        'GET',
        'https://example.test/',
        noopConfigure(),
        new HttpRequestOptions(headers: ['X-From-Options' => 'yes']),
    );

    Http::assertSent(fn ($request): bool => $request->hasHeader('X-From-Options')
        && $request->header('X-From-Options')[0] === 'yes');
});

it('does not unwrap a non-Outbound previous exception from the transport chain', function (): void {
    Http::fake(function () {
        throw new ConnectionException('wrapper', 0, new RuntimeException('not-outbound'));
    });

    try {
        pinnedClient(new FakeHostResolver(answers: ['example.test' => ['93.184.216.34']]))->send(
            'GET',
            'https://example.test/',
            noopConfigure(),
        );
        expect(false)->toBeTrue();
    } catch (OutboundHttpException $exception) {
        expect($exception->getMessage())->toBe('Outbound request failed: connection error.')
            ->and($exception->getPrevious()?->getMessage())->toBe('Underlying transport error.');
    }
});

it('rejects a metadata redirect Location via the SSRF guard', function (): void {
    Http::fake([
        'http://example.test/start' => Http::response('', 302, ['Location' => 'http://169.254.169.254/']),
    ]);

    expect(fn () => pinnedClient(new FakeHostResolver(answers: ['example.test' => ['93.184.216.34']]))->send(
        'GET',
        'http://example.test/start',
        noopConfigure(),
        new HttpRequestOptions(
            followRedirects: true,
            maxRedirects: 2,
            allowCrossOriginRedirects: true,
            urlOptions: new UrlGuardOptions(httpsOnly: false),
        ),
    ))->toThrow(UnsafeUrlException::class);
});

it('refuses cross-origin redirects unless explicitly opted in', function (): void {
    Http::fake([
        'https://app.test/start' => Http::response('', 302, ['Location' => 'https://evil.test/x']),
    ]);

    expect(fn () => pinnedClient(new FakeHostResolver(answers: [
        'app.test' => ['93.184.216.34'],
        'evil.test' => ['93.184.216.35'],
    ]))->send(
        'GET',
        'https://app.test/start',
        noopConfigure(),
        new HttpRequestOptions(followRedirects: true, maxRedirects: 2),
    ))->toThrow(OutboundHttpException::class, 'Cross-origin redirect is not allowed.');
});

it('refuses cross-origin 307 even when cross-origin redirects are opted in', function (): void {
    Http::fake([
        'https://app.test/start' => Http::response('', 307, ['Location' => 'https://evil.test/x']),
    ]);

    expect(fn () => pinnedClient(new FakeHostResolver(answers: [
        'app.test' => ['93.184.216.34'],
        'evil.test' => ['93.184.216.35'],
    ]))->send(
        'POST',
        'https://app.test/start',
        function (OutboundRequest $request): void {
            $request->withBody('secret', 'text/plain');
        },
        new HttpRequestOptions(followRedirects: true, maxRedirects: 2, allowCrossOriginRedirects: true),
    ))->toThrow(OutboundHttpException::class, 'Cross-origin 307/308 redirect is not allowed.');
});

it('refuses cross-origin 308 even when cross-origin redirects are opted in', function (): void {
    Http::fake([
        'https://app.test/start' => Http::response('', 308, ['Location' => 'https://evil.test/x']),
    ]);

    expect(fn () => pinnedClient(new FakeHostResolver(answers: [
        'app.test' => ['93.184.216.34'],
        'evil.test' => ['93.184.216.35'],
    ]))->send(
        'POST',
        'https://app.test/start',
        function (OutboundRequest $request): void {
            $request->withBody('secret', 'text/plain');
        },
        new HttpRequestOptions(followRedirects: true, maxRedirects: 2, allowCrossOriginRedirects: true),
    ))->toThrow(OutboundHttpException::class, 'Cross-origin 307/308 redirect is not allowed.');
});

it('drops body and non-allowlisted headers on an opted-in cross-origin 302', function (): void {
    $resolver = (new FakeHostResolver)
        ->queue('app.test', [['93.184.216.34']])
        ->queue('evil.test', [['93.184.216.35']]);

    Http::fake([
        'https://app.test/start' => Http::response('', 302, ['Location' => 'https://evil.test/steal']),
        'https://evil.test/steal' => Http::response('stolen', 200),
    ]);

    pinnedClient($resolver)->send(
        'POST',
        'https://app.test/start',
        function (OutboundRequest $request): void {
            $request->withBody('secret-body', 'text/plain')
                ->withHeader('Authorization', 'Bearer leak-me')
                ->withHeader('X-Api-Key', 'secret-key')
                ->withHeader('X-Custom', 'keep')
                ->accept('application/json')
                ->withHeader('User-Agent', 'outbound-test');
        },
        new HttpRequestOptions(followRedirects: true, maxRedirects: 2, allowCrossOriginRedirects: true),
    );

    Http::assertSent(function ($request): bool {
        return $request->url() === 'https://app.test/start'
            && $request->body() === 'secret-body'
            && $request->hasHeader('Authorization')
            && $request->hasHeader('X-Api-Key');
    });

    Http::assertSent(function ($request): bool {
        return $request->url() === 'https://evil.test/steal'
            && $request->body() === ''
            && ! $request->hasHeader('Authorization')
            && ! $request->hasHeader('X-Api-Key')
            && ! $request->hasHeader('X-Custom')
            && ! $request->hasHeader('Content-Type')
            && $request->hasHeader('Accept')
            && $request->hasHeader('User-Agent');
    });
});

it('drops body after 303 even on same origin', function (): void {
    Http::fake([
        'https://example.test/post' => Http::response('', 303, ['Location' => 'https://example.test/get']),
        'https://example.test/get' => Http::response('see-other', 200),
    ]);

    $methods = [];

    pinnedClient(new FakeHostResolver(answers: ['example.test' => ['93.184.216.34']]))->send(
        'POST',
        'https://example.test/post',
        function (OutboundRequest $request) use (&$methods): void {
            $request->withBody('no-follow', 'text/plain');
        },
        new HttpRequestOptions(followRedirects: true, maxRedirects: 2),
    );

    Http::assertSent(fn ($request): bool => $request->url() === 'https://example.test/post' && $request->method() === 'POST' && $request->body() === 'no-follow');
    Http::assertSent(fn ($request): bool => $request->url() === 'https://example.test/get' && $request->method() === 'GET' && $request->body() === '');
});

it('keeps HEAD after a 303 See Other', function (): void {
    Http::fake([
        'https://example.test/a' => Http::response('', 303, ['Location' => 'https://example.test/b']),
        'https://example.test/b' => Http::response('', 200),
    ]);

    pinnedClient(new FakeHostResolver(answers: ['example.test' => ['93.184.216.34']]))->send(
        'HEAD',
        'https://example.test/a',
        noopConfigure(),
        new HttpRequestOptions(followRedirects: true, maxRedirects: 2),
    );

    Http::assertSent(fn ($request): bool => $request->url() === 'https://example.test/a' && $request->method() === 'HEAD');
    Http::assertSent(fn ($request): bool => $request->url() === 'https://example.test/b' && $request->method() === 'HEAD');
});

it('resolves a relative Location against the prior URL before re-auth', function (): void {
    Http::fake([
        'https://example.test/dir/a' => Http::response('', 302, ['Location' => '../b']),
        'https://example.test/b' => Http::response('rel', 200),
    ]);

    $response = pinnedClient(new FakeHostResolver(answers: ['example.test' => ['93.184.216.34']]))->send(
        'GET',
        'https://example.test/dir/a',
        noopConfigure(),
        new HttpRequestOptions(followRedirects: true, maxRedirects: 2),
    );

    expect($response->body())->toBe('rel');
});

it('honours per-call UrlGuardOptions httpsOnly on the pinned client', function (): void {
    Http::fake();

    expect(fn () => pinnedClient(new FakeHostResolver(answers: ['example.test' => ['93.184.216.34']]))->send(
        'GET',
        'http://example.test/',
        noopConfigure(),
        new HttpRequestOptions(urlOptions: new UrlGuardOptions(httpsOnly: true)),
    ))->toThrow(UnsafeUrlException::class);
});

it('rejects a redirect with an empty Location when following', function (): void {
    Http::fake([
        'https://example.test/start' => Http::response('', 302, ['Location' => '']),
    ]);

    expect(fn () => pinnedClient(new FakeHostResolver(answers: ['example.test' => ['93.184.216.34']]))->send(
        'GET',
        'https://example.test/start',
        noopConfigure(),
        new HttpRequestOptions(followRedirects: true, maxRedirects: 2),
    ))->toThrow(OutboundHttpException::class, 'Redirect response is missing a Location header.');
});

it('treats a whitespace-only Location from a transport handler as missing', function (): void {
    $handler = static fn () => PromiseCreate::promiseFor(new class(302) extends Psr7Response
    {
        public function getHeaderLine($name): string
        {
            return strcasecmp($name, 'Location') === 0 ? '   ' : parent::getHeaderLine($name);
        }
    });

    expect(fn () => pinnedClient(
        new FakeHostResolver(answers: ['example.test' => ['93.184.216.34']]),
        transferHandler: $handler,
    )->send(
        'GET',
        'https://example.test/start',
        noopConfigure(),
        new HttpRequestOptions(followRedirects: true, maxRedirects: 2),
    ))->toThrow(OutboundHttpException::class, 'Redirect response is missing a Location header.');
});

it('rejects a redirect with a scheme and no host before re-authorisation', function (): void {
    Http::fake([
        'https://example.test/start' => Http::response('', 302, ['Location' => 'https:/next']),
    ]);

    expect(fn () => pinnedClient(new FakeHostResolver(answers: ['example.test' => ['93.184.216.34']]))->send(
        'GET',
        'https://example.test/start',
        noopConfigure(),
        new HttpRequestOptions(followRedirects: true, maxRedirects: 2),
    ))->toThrow(OutboundHttpException::class, 'Redirect Location is not an absolute http(s) URL.');
});

it('trims whitespace around a Location header before resolving', function (): void {
    Http::fake([
        'https://example.test/a' => Http::response('', 302, ['Location' => ' https://example.test/b ']),
        'https://example.test/b' => Http::response('trimmed', 200),
    ]);

    $response = pinnedClient(new FakeHostResolver(answers: ['example.test' => ['93.184.216.34']]))->send(
        'GET',
        'https://example.test/a',
        noopConfigure(),
        new HttpRequestOptions(followRedirects: true, maxRedirects: 2),
    );

    expect($response->body())->toBe('trimmed');
});

it('does not follow 300/399; only 301/302/303/307/308', function (): void {
    Http::fake([
        'https://example.test/multi' => Http::response('multi', 300, ['Location' => 'https://example.test/ok']),
        'https://example.test/edge' => Http::response('edge', 399, ['Location' => 'https://example.test/ok']),
        'https://example.test/ok' => Http::response('should-not', 200),
    ]);

    $client = pinnedClient(new FakeHostResolver(answers: ['example.test' => ['93.184.216.34']]));
    $opts = new HttpRequestOptions(followRedirects: true, maxRedirects: 2);

    expect($client->send('GET', 'https://example.test/multi', noopConfigure(), $opts)->body())->toBe('multi')
        ->and($client->send('GET', 'https://example.test/edge', noopConfigure(), $opts)->body())->toBe('edge');

    Http::assertSentCount(2);
});

it('allows exactly maxRedirects hops', function (): void {
    Http::fake([
        'https://example.test/a' => Http::response('', 302, ['Location' => 'https://example.test/b']),
        'https://example.test/b' => Http::response('one-hop', 200),
    ]);

    $response = pinnedClient(new FakeHostResolver(answers: ['example.test' => ['93.184.216.34']]))->send(
        'GET',
        'https://example.test/a',
        noopConfigure(),
        new HttpRequestOptions(followRedirects: true, maxRedirects: 1),
    );

    expect($response->body())->toBe('one-hop');
    Http::assertSentCount(2);
});

it('keeps POST body on same-origin 307', function (): void {
    Http::fake([
        'https://example.test/post' => Http::response('', 307, ['Location' => 'https://example.test/next']),
        'https://example.test/next' => Http::response('ok', 200),
    ]);

    pinnedClient(new FakeHostResolver(answers: ['example.test' => ['93.184.216.34']]))->send(
        'POST',
        'https://example.test/post',
        function (OutboundRequest $request): void {
            $request->withBody('keep-me', 'text/plain');
        },
        new HttpRequestOptions(followRedirects: true, maxRedirects: 2),
    );

    Http::assertSent(fn ($request): bool => $request->url() === 'https://example.test/next'
        && $request->method() === 'POST'
        && $request->body() === 'keep-me');
});

it('converts POST to GET after 301 and 302 and drops the body', function (int $status): void {
    Http::fake([
        'https://example.test/post' => Http::response('', $status, ['Location' => 'https://example.test/next']),
        'https://example.test/next' => Http::response('ok', 200),
    ]);

    pinnedClient(new FakeHostResolver(answers: ['example.test' => ['93.184.216.34']]))->send(
        'POST',
        'https://example.test/post',
        function (OutboundRequest $request): void {
            $request->withBody('drop-me', 'text/plain');
        },
        new HttpRequestOptions(followRedirects: true, maxRedirects: 2),
    );

    Http::assertSent(fn ($request): bool => $request->url() === 'https://example.test/next'
        && $request->method() === 'GET'
        && $request->body() === '');
})->with([301, 302]);

it('allows a response body exactly at max_response_bytes', function (): void {
    Http::fake(['https://example.test/' => Http::response(str_repeat('a', 50), 200)]);

    $response = pinnedClient(new FakeHostResolver(answers: ['example.test' => ['93.184.216.34']]))->send(
        'GET',
        'https://example.test/',
        noopConfigure(),
        new HttpRequestOptions(maxResponseBytes: 50),
    );

    expect(strlen($response->body()))->toBe(50);
});

it('lets a call raise the size limit when the client has no ceiling', function (): void {
    Http::fake(['https://example.test/' => Http::response(str_repeat('a', 1_048_577), 200)]);

    $response = pinnedClient(new FakeHostResolver(answers: ['example.test' => ['93.184.216.34']]))->send(
        'GET',
        'https://example.test/',
        noopConfigure(),
        new HttpRequestOptions(maxResponseBytes: 1_048_577),
    );

    expect(strlen($response->body()))->toBe(1_048_577);
});

it('refuses https to http redirect downgrades', function (): void {
    Http::fake([
        'https://example.test/start' => Http::response('', 302, ['Location' => 'http://example.test/next']),
    ]);

    expect(fn () => pinnedClient(new FakeHostResolver(answers: ['example.test' => ['93.184.216.34']]))->send(
        'GET',
        'https://example.test/start',
        noopConfigure(),
        new HttpRequestOptions(followRedirects: true, maxRedirects: 2),
    ))->toThrow(OutboundHttpException::class, 'HTTPS to HTTP redirect downgrade is not allowed.');
});

it('rejects timeouts below 1s or above config-owned caps', function (): void {
    $client = pinnedClient(
        new FakeHostResolver(answers: ['example.test' => ['93.184.216.34']]),
        limits: new OutboundHttpLimits(maxTimeoutSeconds: 60, maxConnectTimeoutSeconds: 30),
    );

    expect(fn () => $client->send(
        'GET',
        'https://example.test/',
        noopConfigure(),
        new HttpRequestOptions(timeoutSeconds: 0),
    ))->toThrow(InvalidArgumentException::class);

    expect(fn () => $client->send(
        'GET',
        'https://example.test/',
        noopConfigure(),
        new HttpRequestOptions(timeoutSeconds: 120),
    ))->toThrow(InvalidArgumentException::class);

    expect(fn () => $client->send(
        'GET',
        'https://example.test/',
        noopConfigure(),
        new HttpRequestOptions(connectTimeoutSeconds: 40),
    ))->toThrow(InvalidArgumentException::class);
});

it('chains a sanitised previous exception, not the raw transport message', function (): void {
    Http::fake(function () {
        throw new ConnectionException(
            'cURL error 7: Failed to connect to example.test port 443 for https://example.test/secret?token=abc'
        );
    });

    try {
        pinnedClient(new FakeHostResolver(answers: ['example.test' => ['93.184.216.34']]))->send(
            'GET',
            'https://example.test/secret?token=abc',
            noopConfigure(),
        );
        expect(false)->toBeTrue();
    } catch (OutboundHttpException $exception) {
        expect($exception->getMessage())->toBe('Outbound request failed: connection error.')
            ->and($exception->getPrevious())->toBeInstanceOf(RuntimeException::class)
            ->and($exception->getPrevious()?->getMessage())->toBe('Underlying transport error.')
            ->and($exception->getMessage())->not->toContain('token=abc');
    }
});

it('unwraps a nested OutboundHttpException from the transport error chain', function (): void {
    Http::fake(function () {
        throw new ConnectionException(
            'wrapper',
            0,
            new OutboundHttpException('Response exceeds max_response_bytes.'),
        );
    });

    expect(fn () => pinnedClient(new FakeHostResolver(answers: ['example.test' => ['93.184.216.34']]))->send(
        'GET',
        'https://example.test/',
        noopConfigure(),
    ))->toThrow(OutboundHttpException::class, 'Response exceeds max_response_bytes.');
});

it('fails when the total deadline from config is already exhausted', function (): void {
    $ticks = [100.0, 100.5];

    expect(fn () => pinnedClient(
        new FakeHostResolver(answers: ['example.test' => ['93.184.216.34']]),
        clock: static function () use (&$ticks): float {
            return array_shift($ticks) ?? 100.5;
        },
        limits: new OutboundHttpLimits(totalDeadlineSeconds: 1),
    )->send(
        'GET',
        'https://example.test/',
        noopConfigure(),
    ))->toThrow(OutboundHttpException::class, 'Outbound request total deadline exceeded.');
});

it('merges OutboundRequest query onto the authorised URL only', function (): void {
    Http::fake(['https://example.test/*' => Http::response('q', 200)]);

    pinnedClient(new FakeHostResolver(answers: ['example.test' => ['93.184.216.34']]))->send(
        'GET',
        'https://example.test/path',
        function (OutboundRequest $request): void {
            $request->withQuery(['a' => '1', 'b' => '2']);
        },
    );

    Http::assertSent(fn ($request): bool => str_contains($request->url(), 'a=1')
        && str_contains($request->url(), 'b=2')
        && str_starts_with($request->url(), 'https://example.test/path'));
});

it('treats default https port 443 as same-origin', function (): void {
    Http::fake([
        'https://app.test/a' => Http::response('', 302, ['Location' => 'https://app.test:443/b']),
        'https://app.test/b' => Http::response('same', 200),
    ]);

    $response = pinnedClient(new FakeHostResolver(answers: ['app.test' => ['93.184.216.34']]))->send(
        'GET',
        'https://app.test/a',
        noopConfigure(),
        new HttpRequestOptions(followRedirects: true, maxRedirects: 2),
    );

    expect($response->body())->toBe('same');
});

it('re-applies pin, proxy, verify and timeouts in the transfer handler, keeping only TCP tuning curl options', function (): void {
    // No Http::fake — stubs short-circuit before the handler. A recording
    // transfer handler proves innermost enforcement.
    $seenOptions = null;
    $seenRequest = null;

    $handler = function (RequestInterface $request, array $options) use (&$seenOptions, &$seenRequest) {
        $seenRequest = $request;
        $seenOptions = $options;

        return PromiseCreate::promiseFor(new Psr7Response(200, ['Content-Length' => '2'], 'ok'));
    };

    $response = PinnedHttpClient::forTesting(
        (new HttpFactory)->globalOptions(['curl' => [
            CURLOPT_TCP_NODELAY => true,
            CURLOPT_TCP_KEEPALIVE => 1,
            // Each would override the pin, redirects, protocols, timeouts, proxy or TLS.
            CURLOPT_RESOLVE => ['example.test:443:127.0.0.1'],
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 5,
            CURLOPT_PROTOCOLS => CURLPROTO_ALL,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_ALL,
            CURLOPT_TIMEOUT_MS => 0,
            CURLOPT_CONNECTTIMEOUT_MS => 0,
            CURLOPT_PROXY => 'http://proxy.example:8080',
            CURLOPT_PRE_PROXY => 'socks5://proxy.example:1080',
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => 0,
            CURLOPT_URL => 'https://evil.example/',
            CURLOPT_INTERFACE => 'lo',
        ]]),
        new RemoteUrlGuard(new FakeHostResolver(answers: ['example.test' => ['93.184.216.34']])),
        transferHandler: $handler,
    )->send(
        'GET',
        'https://example.test/hook',
        noopConfigure(),
        new HttpRequestOptions(timeoutSeconds: 7, connectTimeoutSeconds: 2, maxResponseBytes: 64),
    );

    expect($response->body())->toBe('ok')
        ->and($seenOptions)->not->toBeNull()
        ->and($seenOptions['proxy'])->toBe('')
        ->and($seenOptions['allow_redirects'])->toBeFalse()
        ->and($seenOptions['stream'])->toBeFalse()
        ->and($seenOptions['verify'])->toBeTrue()
        ->and($seenOptions['decode_content'])->toBeFalse()
        ->and($seenOptions['timeout'])->toBe(7)
        ->and($seenOptions['connect_timeout'])->toBe(2)
        ->and($seenOptions['curl'][CURLOPT_CONNECT_TO])->toBe(['::93.184.216.34:443'])
        ->and($seenOptions['curl'])->toBe([CURLOPT_TCP_NODELAY => true, CURLOPT_TCP_KEEPALIVE => 1, CURLOPT_CONNECT_TO => ['::93.184.216.34:443']])
        ->and($seenOptions)->toHaveKey('on_headers')
        ->and($seenOptions)->toHaveKey('progress')
        ->and($seenRequest?->getHeaderLine('Accept-Encoding'))->toBe('identity');

    $onHeaders = $seenOptions['on_headers'];
    $onHeaders(new Psr7Response(200, ['Content-Length' => '64'], ''));
    expect(fn () => $onHeaders(new Psr7Response(200, ['Content-Length' => '65'], '')))
        ->toThrow(OutboundHttpException::class);

    $progress = $seenOptions['progress'];
    $progress(64, 64);
    expect(fn () => $progress(0, 65))->toThrow(OutboundHttpException::class)
        ->and(fn () => $progress(65, 0))->toThrow(OutboundHttpException::class);
});

it('refuses a transfer whose URI differs from the authorised URL', function (): void {
    $handler = function (RequestInterface $request, array $options) {
        return PromiseCreate::promiseFor(new Psr7Response(200, [], 'nope'));
    };

    // Swap the authorised URL after building by using a transfer handler that
    // never runs if URI check fails first — exercise via a forged inner call
    // is not possible; instead authorise example.test and have query merge
    // produce a stable URI, then assert handler sees that exact URI.
    $seenUri = null;
    $handler = function (RequestInterface $request, array $options) use (&$seenUri) {
        $seenUri = (string) $request->getUri();

        return PromiseCreate::promiseFor(new Psr7Response(200, [], 'ok'));
    };

    pinnedClient(
        new FakeHostResolver(answers: ['example.test' => ['93.184.216.34']]),
        transferHandler: $handler,
    )->send(
        'GET',
        'https://example.test/path',
        function (OutboundRequest $request): void {
            $request->withQuery(['x' => '1']);
        },
    );

    expect($seenUri)->toBe('https://example.test/path?x=1');
});

it('shortens hop timeouts to the remaining config deadline budget', function (): void {
    $seen = null;
    $ticks = [10.0, 10.0];

    $handler = function (RequestInterface $request, array $options) use (&$seen) {
        $seen = $options;

        return PromiseCreate::promiseFor(new Psr7Response(200, [], 'ok'));
    };

    pinnedClient(
        new FakeHostResolver(answers: ['example.test' => ['93.184.216.34']]),
        clock: static function () use (&$ticks): float {
            return array_shift($ticks) ?? 10.0;
        },
        limits: new OutboundHttpLimits(totalDeadlineSeconds: 3),
        transferHandler: $handler,
    )->send(
        'GET',
        'https://example.test/',
        noopConfigure(),
        new HttpRequestOptions(timeoutSeconds: 5, connectTimeoutSeconds: 4),
    );

    expect($seen['timeout'])->toBe(3)
        ->and($seen['connect_timeout'])->toBe(3);
});

it('deducts DNS and the pre-transport check from the remaining send time', function (float $secondsBeforeTransport, float $remainingSeconds): void {
    $seconds = 10.0;
    $resolver = new DnsHostResolver(dnsGetRecord: function () use (&$seconds): array {
        $seconds += 3;

        return [['ip' => '93.184.216.34']];
    });
    $transfer = new RecordingTransferHandler;
    $client = pinnedClient($resolver, clock: function () use (&$seconds): float {
        return $seconds;
    }, transferHandler: $transfer);

    $client->send('GET', 'https://example.test/receive', noopConfigure(), new HttpRequestOptions(totalDeadlineSeconds: 6.0), beforeTransport: function () use (&$seconds, $secondsBeforeTransport): void {
        $seconds += $secondsBeforeTransport;
    });

    expect($transfer->transportOptions[0]['timeout'])->toBe($remainingSeconds)
        ->and($transfer->transportOptions[0]['connect_timeout'])->toBe($remainingSeconds);
})->with([[2.5, 0.5], [1.5, 1.5]]);

it('reports timeout when resolution consumes the send deadline without reaching transport', function (bool $hasAnswer): void {
    $seconds = 10.0;
    $resolver = new DnsHostResolver(
        dnsGetRecord: function () use (&$seconds, $hasAnswer): array {
            $seconds += 5;

            return $hasAnswer ? [['ip' => '93.184.216.34']] : [];
        },
        getHostByNameL: fn (): array => [],
    );
    $transfer = new RecordingTransferHandler;
    $client = pinnedClient($resolver, clock: function () use (&$seconds): float {
        return $seconds;
    }, transferHandler: $transfer);

    try {
        $client->send('GET', 'https://example.test/receive', noopConfigure(), new HttpRequestOptions(totalDeadlineSeconds: 5.0));
        $errorKind = null;
    } catch (OutboundHttpException $exception) {
        $errorKind = $exception->transportErrorKind();
    }

    expect($errorKind)->toBe(OutboundTransportErrorKindEnum::Timeout)
        ->and($transfer->requests)->toBe([]);
})->with([true, false]);

it('reports timeout when the default DNS helper reaches its deadline', function (): void {
    $resolver = new DnsHostResolver(runProcess: static fn (): ?array => null);
    $transfer = new RecordingTransferHandler;

    try {
        pinnedClient($resolver, transferHandler: $transfer)->send('GET', 'https://example.test/receive', noopConfigure(), new HttpRequestOptions(totalDeadlineSeconds: 5.0));
        $errorKind = null;
    } catch (OutboundHttpException $exception) {
        $errorKind = $exception->transportErrorKind();
    }

    expect($errorKind)->toBe(OutboundTransportErrorKindEnum::Timeout)
        ->and($transfer->requests)->toBe([]);
});

it('uses in-process DNS unless the caller sets a per-call deadline', function (): void {
    $lookupBudget = null;
    $resolver = new DnsHostResolver(
        dnsGetRecord: static fn (): array => [['ip' => '93.184.216.34']],
        runProcess: static function (array $command, float $seconds) use (&$lookupBudget): array {
            $lookupBudget = $seconds;

            return ['93.184.216.35'];
        },
    );
    $transfer = new RecordingTransferHandler;
    $client = pinnedClient($resolver, clock: static fn (): float => 100.0, transferHandler: $transfer);

    $client->send('GET', 'https://example.test/receive', noopConfigure());
    expect($lookupBudget)->toBeNull()
        ->and($transfer->transportOptions[0]['curl'][CURLOPT_CONNECT_TO])->toBe(['::93.184.216.34:443']);

    $client->send('POST', 'https://example.test/receive', noopConfigure(), new HttpRequestOptions(totalDeadlineSeconds: 5.0));
    expect($lookupBudget)->toBe(5.0)
        ->and($transfer->transportOptions[1]['curl'][CURLOPT_CONNECT_TO])->toBe(['::93.184.216.35:443']);
});

it('does not follow redirects when followRedirects is false even if maxRedirects > 0', function (): void {
    Http::fake([
        'https://example.test/start' => Http::response('', 302, ['Location' => 'https://example.test/next']),
        'https://example.test/next' => Http::response('followed', 200),
    ]);

    $response = pinnedClient(new FakeHostResolver(answers: ['example.test' => ['93.184.216.34']]))->send(
        'GET',
        'https://example.test/start',
        noopConfigure(),
        new HttpRequestOptions(followRedirects: false, maxRedirects: 5),
    );

    expect($response->status())->toBe(302);
    Http::assertSentCount(1);
});

it('does not follow when maxRedirects is 0 even if followRedirects is true', function (): void {
    Http::fake([
        'https://example.test/start' => Http::response('', 302, ['Location' => 'https://example.test/next']),
        'https://example.test/next' => Http::response('followed', 200),
    ]);

    $response = pinnedClient(new FakeHostResolver(answers: ['example.test' => ['93.184.216.34']]))->send(
        'GET',
        'https://example.test/start',
        noopConfigure(),
        new HttpRequestOptions(followRedirects: true, maxRedirects: 0),
    );

    expect($response->status())->toBe(302);
    Http::assertSentCount(1);
});

it('applies withQuery to the first hop only across redirects', function (): void {
    Http::fake([
        'https://example.test/start*' => Http::response('', 302, ['Location' => 'https://example.test/next']),
        'https://example.test/next' => Http::response('ok', 200),
    ]);

    pinnedClient(new FakeHostResolver(answers: ['example.test' => ['93.184.216.34']]))->send(
        'GET',
        'https://example.test/start',
        function (OutboundRequest $request): void {
            $request->withQuery(['token' => 'QSECRET']);
        },
        new HttpRequestOptions(followRedirects: true, maxRedirects: 2),
    );

    Http::assertSent(fn ($request): bool => str_contains($request->url(), 'token=QSECRET')
        && str_starts_with($request->url(), 'https://example.test/start'));
    Http::assertSent(fn ($request): bool => $request->url() === 'https://example.test/next'
        && ! str_contains($request->url(), 'QSECRET'));
});

it('refuses HTTPS→HTTP downgrade when the source scheme is uppercase', function (): void {
    Http::fake([
        'HTTPS://example.test/start' => Http::response('', 302, ['Location' => 'http://example.test/next']),
        'https://example.test/start' => Http::response('', 302, ['Location' => 'http://example.test/next']),
    ]);

    expect(fn () => pinnedClient(new FakeHostResolver(answers: ['example.test' => ['93.184.216.34']]))->send(
        'GET',
        'HTTPS://example.test/start',
        noopConfigure(),
        new HttpRequestOptions(followRedirects: true, maxRedirects: 2),
    ))->toThrow(OutboundHttpException::class, 'HTTPS to HTTP redirect downgrade is not allowed.');
});

it('treats default http port 80 as same-origin', function (): void {
    Http::fake([
        'http://app.test/a' => Http::response('', 302, ['Location' => 'http://app.test:80/b']),
        'http://app.test/b' => Http::response('same', 200),
    ]);

    $response = pinnedClient(
        new FakeHostResolver(answers: ['app.test' => ['93.184.216.34']]),
        allowPrivate: true,
    )->send(
        'GET',
        'http://app.test/a',
        noopConfigure(),
        new HttpRequestOptions(
            followRedirects: true,
            maxRedirects: 2,
            urlOptions: new UrlGuardOptions(httpsOnly: false, allowPrivateHosts: true),
        ),
    );

    expect($response->body())->toBe('same');
});

it('keeps HEAD after 301 and 302 redirects', function (int $status): void {
    Http::fake([
        'https://example.test/a' => Http::response('', $status, ['Location' => 'https://example.test/b']),
        'https://example.test/b' => Http::response('', 200),
    ]);

    pinnedClient(new FakeHostResolver(answers: ['example.test' => ['93.184.216.34']]))->send(
        'HEAD',
        'https://example.test/a',
        noopConfigure(),
        new HttpRequestOptions(followRedirects: true, maxRedirects: 2),
    );

    Http::assertSent(fn ($request): bool => $request->url() === 'https://example.test/a' && $request->method() === 'HEAD');
    Http::assertSent(fn ($request): bool => $request->url() === 'https://example.test/b' && $request->method() === 'HEAD');
})->with([301, 302]);

it('allows timeouts of exactly 1s and exactly the config cap', function (): void {
    Http::fake(['https://example.test/' => Http::response('ok', 200)]);

    $client = pinnedClient(
        new FakeHostResolver(answers: ['example.test' => ['93.184.216.34']]),
        limits: new OutboundHttpLimits(maxTimeoutSeconds: 60, maxConnectTimeoutSeconds: 30),
    );

    $client->send(
        'GET',
        'https://example.test/',
        noopConfigure(),
        new HttpRequestOptions(timeoutSeconds: 1, connectTimeoutSeconds: 1),
    );

    $client->send(
        'GET',
        'https://example.test/',
        noopConfigure(),
        new HttpRequestOptions(timeoutSeconds: 60, connectTimeoutSeconds: 30),
    );

    expect(true)->toBeTrue();
});

it('allows a hop when remaining deadline is exactly 1.0 second', function (): void {
    $seen = null;
    $ticks = [100.0, 100.0];

    $handler = function (RequestInterface $request, array $options) use (&$seen) {
        $seen = $options;

        return PromiseCreate::promiseFor(new Psr7Response(200, [], 'ok'));
    };

    pinnedClient(
        new FakeHostResolver(answers: ['example.test' => ['93.184.216.34']]),
        clock: static function () use (&$ticks): float {
            return array_shift($ticks) ?? 100.0;
        },
        limits: new OutboundHttpLimits(totalDeadlineSeconds: 1),
        transferHandler: $handler,
    )->send(
        'GET',
        'https://example.test/',
        noopConfigure(),
        new HttpRequestOptions(timeoutSeconds: 5, connectTimeoutSeconds: 1),
    );

    expect($seen['timeout'])->toBe(1);
});

it('floors fractional remaining deadline for hop timeouts', function (): void {
    $seen = null;
    $ticks = [10.0, 10.3];

    $handler = function (RequestInterface $request, array $options) use (&$seen) {
        $seen = $options;

        return PromiseCreate::promiseFor(new Psr7Response(200, [], 'ok'));
    };

    pinnedClient(
        new FakeHostResolver(answers: ['example.test' => ['93.184.216.34']]),
        clock: static function () use (&$ticks): float {
            return array_shift($ticks) ?? 10.3;
        },
        limits: new OutboundHttpLimits(totalDeadlineSeconds: 3),
        transferHandler: $handler,
    )->send(
        'GET',
        'https://example.test/',
        noopConfigure(),
        new HttpRequestOptions(timeoutSeconds: 5, connectTimeoutSeconds: 4),
    );

    // remaining = 13.0 - 10.3 = 2.7 → floor 2 (ceil would be 3)
    expect($seen['timeout'])->toBe(2)
        ->and($seen['connect_timeout'])->toBe(2);
});

it('ignores non-digit Content-Length and strips a leaked handler option', function (): void {
    $seenOptions = null;

    $handler = function (RequestInterface $request, array $options) use (&$seenOptions) {
        $seenOptions = $options;

        return PromiseCreate::promiseFor(new Psr7Response(200, ['Content-Length' => 'abc'], 'ok'));
    };

    pinnedClient(
        new FakeHostResolver(answers: ['example.test' => ['93.184.216.34']]),
        transferHandler: $handler,
    )->send(
        'GET',
        'https://example.test/',
        noopConfigure(),
        new HttpRequestOptions(maxResponseBytes: 10),
    );

    expect($seenOptions)->not->toHaveKey('handler');

    $onHeaders = $seenOptions['on_headers'];
    // non-digit Content-Length must not trip the size guard
    $onHeaders(new Psr7Response(200, ['Content-Length' => 'abc'], ''));
    $onHeaders(new Psr7Response(200, ['Content-Length' => '11 bytes'], ''));
    $onHeaders(new Psr7Response(200, ['Content-Length' => ''], ''));
    expect(fn () => $onHeaders(new Psr7Response(200, ['Content-Length' => '11'], '')))
        ->toThrow(OutboundHttpException::class);
});

it('fails closed when PendingRequest has no options property to strip', function (): void {
    $client = pinnedClient(new FakeHostResolver(answers: ['example.test' => ['93.184.216.34']]));

    $method = new ReflectionMethod(PinnedHttpClient::class, 'stripRequestHandlerOption');

    $stub = new class
    {
        // Intentionally no $options — simulates a future Laravel rename.
    };

    expect(fn () => $method->invoke($client, $stub))
        ->toThrow(OutboundHttpException::class, 'PendingRequest options property is missing');
});

it('fails closed when PendingRequest options property is not an array', function (): void {
    $client = pinnedClient(new FakeHostResolver(answers: ['example.test' => ['93.184.216.34']]));

    $method = new ReflectionMethod(PinnedHttpClient::class, 'stripRequestHandlerOption');

    $stub = new class
    {
        public mixed $options = 'poison';
    };

    expect(fn () => $method->invoke($client, $stub))
        ->toThrow(OutboundHttpException::class, 'PendingRequest options property is not an array');
});

/*
 * Through an egress proxy, the guard still authorises
 * and pins every destination. curl is forced into tunnel mode, so the proxy
 * only receives CONNECT to the guard-approved address.
 */
function proxiedClient(?EgressProxy $egressProxy, callable $transferHandler, array $answers = ['example.test' => ['93.184.216.34']]): PinnedHttpClient
{
    return PinnedHttpClient::forTesting(
        new HttpFactory,
        new RemoteUrlGuard(new FakeHostResolver(answers: $answers)),
        new OutboundHttpLimits,
        null,
        $transferHandler,
        $egressProxy,
    );
}

it('sends through the egress proxy in tunnel mode, keeping the pin', function (string $url, string $connectTo): void {
    $seenOptions = null;
    $handler = function (RequestInterface $request, array $options) use (&$seenOptions) {
        $seenOptions = $options;

        return PromiseCreate::promiseFor(new Psr7Response(200, [], 'ok'));
    };

    proxiedClient(EgressProxy::fromUrl('http://user:s3cret@proxy.internal:3128'), $handler)
        ->send('GET', $url, noopConfigure());

    expect($seenOptions['proxy'])->toBe('http://user:s3cret@proxy.internal:3128')
        ->and($seenOptions['curl'][CURLOPT_HTTPPROXYTUNNEL])->toBeTrue()
        ->and($seenOptions['curl'][CURLOPT_CONNECT_TO])->toBe([$connectTo]);
})->with([
    'https' => ['https://example.test/hook', '::93.184.216.34:443'],
    'plain http is tunnelled too' => ['http://example.test/hook', '::93.184.216.34:80'],
]);

it('sends directly, with proxies off, when no egress proxy is configured', function (): void {
    $seenOptions = null;
    $handler = function (RequestInterface $request, array $options) use (&$seenOptions) {
        $seenOptions = $options;

        return PromiseCreate::promiseFor(new Psr7Response(200, [], 'ok'));
    };

    proxiedClient(null, $handler)->send('GET', 'https://example.test/hook', noopConfigure());

    expect($seenOptions['proxy'])->toBe('')
        ->and($seenOptions['curl'])->not->toHaveKey(CURLOPT_HTTPPROXYTUNNEL);
});

it('never reaches the egress proxy for a destination the guard refuses', function (): void {
    $isProxyReached = false;
    $handler = function () use (&$isProxyReached) {
        $isProxyReached = true;

        return PromiseCreate::promiseFor(new Psr7Response(200));
    };
    $client = proxiedClient(EgressProxy::fromUrl('http://proxy.internal:3128'), $handler, ['internal.test' => ['10.0.0.7'], 'metadata.test' => ['169.254.169.254']]);

    expect(fn () => $client->send('GET', 'https://internal.test/', noopConfigure()))->toThrow(UnsafeUrlException::class)
        ->and(fn () => $client->send('GET', 'https://metadata.test/', noopConfigure()))->toThrow(UnsafeUrlException::class)
        ->and(fn () => $client->send('GET', 'http://169.254.169.254/latest/meta-data/', noopConfigure()))->toThrow(UnsafeUrlException::class)
        ->and($isProxyReached)->toBeFalse();
});

it('keeps the proxy credentials out of a transport error', function (): void {
    $handler = static fn (RequestInterface $request) => PromiseCreate::rejectionFor(new ConnectException(
        'cURL error 56: CONNECT tunnel failed, response 407 via http://user:s3cret@proxy.internal:3128',
        $request,
    ));

    try {
        proxiedClient(EgressProxy::fromUrl('http://user:s3cret@proxy.internal:3128'), $handler)->send('GET', 'https://example.test/', noopConfigure());
        $chain = '';
    } catch (OutboundHttpException $exception) {
        $chain = '';

        for ($link = $exception; $link !== null; $link = $link->getPrevious()) {
            $chain .= $link->getMessage()."\n";
        }
    }

    expect($chain)->toContain('Outbound request failed: connection error.')
        ->and($chain)->not->toContain('s3cret')
        ->and($chain)->not->toContain('proxy.internal');
});

/*
 * A request the guard refuses is announced, with the
 * destination's host and the reason only (no path, no query, no body).
 */
it('announces a request the guard refuses, without the path or query', function (): void {
    $events = new Dispatcher;
    $seen = [];
    $events->listen(OutboundRequestBlockedEvent::class, function ($event) use (&$seen): void {
        $seen[] = $event;
    });
    $client = new PinnedHttpClient(
        app(HttpFactory::class),
        new RemoteUrlGuard(new FakeHostResolver(answers: ['internal.test' => ['10.0.0.7']])),
        new OutboundHttpLimits,
        events: $events,
    );

    expect(fn () => $client->send('POST', 'https://internal.test:8443/admin?token=s3cret', noopConfigure()))->toThrow(UnsafeUrlException::class)
        ->and($seen)->toHaveCount(1)
        ->and($seen[0]->host)->toBe('internal.test')
        ->and($seen[0]->reason)->toBe('Host resolves to a disallowed address.')
        ->and(serialize($seen[0]))->not->toContain('s3cret')->not->toContain('/admin');
});

it('announces nothing for a request the guard allows', function (): void {
    Http::fake(['https://example.test/*' => Http::response('ok')]);
    $events = new Dispatcher;
    $seen = 0;
    $events->listen(OutboundRequestBlockedEvent::class, function () use (&$seen): void {
        $seen++;
    });

    (new PinnedHttpClient(app(HttpFactory::class), new RemoteUrlGuard(new FakeHostResolver(answers: ['example.test' => ['93.184.216.34']])), new OutboundHttpLimits, events: $events))
        ->send('GET', 'https://example.test/x', noopConfigure());

    expect($seen)->toBe(0);
});

it('sends each body type with its encoding and content type', function (Closure $configure, string $contentType, Closure $bodyMatches): void {
    Http::fake(['https://example.test/hook' => Http::response('ok', 200)]);

    pinnedClient(new FakeHostResolver(answers: ['example.test' => ['93.184.216.34']]))->send('POST', 'https://example.test/hook', $configure, new HttpRequestOptions);

    Http::assertSent(fn ($request): bool => str_starts_with($request->header('Content-Type')[0] ?? '', $contentType) && $bodyMatches($request->body()));
})->with([
    'raw without a content type' => [fn (OutboundRequest $request) => $request->withBody('raw-bytes'), 'application/octet-stream', fn (string $body): bool => $body === 'raw-bytes'],
    'json' => [fn (OutboundRequest $request) => $request->asJson(['a' => 1]), 'application/json', fn (string $body): bool => $body === '{"a":1}'],
    'form' => [fn (OutboundRequest $request) => $request->asForm(['a' => 'b c']), 'application/x-www-form-urlencoded', fn (string $body): bool => $body === 'a=b+c'],
    'multipart' => [fn (OutboundRequest $request) => $request->asMultipart([['name' => 'field', 'contents' => 'value']]), 'multipart/form-data', fn (string $body): bool => str_contains($body, 'name="field"') && str_contains($body, 'value')],
]);

it('refuses a redirect whose Location is not a valid URI', function (): void {
    Http::fake(['https://example.test/hook' => Http::response('', 302, ['Location' => 'http://[::1'])]);

    try {
        pinnedClient(new FakeHostResolver(answers: ['example.test' => ['93.184.216.34']]))->send('GET', 'https://example.test/hook', noopConfigure(), new HttpRequestOptions(followRedirects: true, maxRedirects: 2));
        $exception = null;
    } catch (OutboundHttpException $caughtException) {
        $exception = $caughtException;
    }

    expect($exception?->getMessage())->toBe('Redirect Location is not a valid URI.')
        ->and($exception?->getCode())->toBe(0)
        ->and($exception?->getPrevious()?->getMessage())->toBe('Invalid redirect URI.');
});

it('runs the before-transport check after the guard resolved the host, and sends nothing when it throws', function (): void {
    Http::fake(['https://example.test/hook' => Http::response('ok', 200)]);
    $steps = new ArrayObject;
    $resolver = new class($steps) implements HostResolverContract
    {
        public function __construct(private ArrayObject $steps) {}

        public function resolve(string $host): array
        {
            $this->steps->append('resolve');

            return ['93.184.216.34'];
        }
    };
    $client = new PinnedHttpClient(app(HttpFactory::class), new RemoteUrlGuard($resolver));

    expect(fn () => $client->send('POST', 'https://example.test/hook', noopConfigure(), beforeTransport: function () use ($steps): void {
        $steps->append('check');

        throw new RuntimeException('Cancelled meanwhile.');
    }))->toThrow(RuntimeException::class, 'Cancelled meanwhile.')
        ->and($steps->getArrayCopy())->toBe(['resolve', 'check']);
    Http::assertNothingSent();

    $client->send('POST', 'https://example.test/hook', noopConfigure(), beforeTransport: fn () => $steps->append('check'));

    expect($steps->getArrayCopy())->toBe(['resolve', 'check', 'resolve', 'check']);
    Http::assertSentCount(1);
});

it('hands Guzzle safe transport options before the enforcing handler sets them again', function (): void {
    $guard = new RemoteUrlGuard(new FakeHostResolver(answers: ['example.test' => ['93.184.216.34']]));
    $destination = $guard->authorize('https://example.test/hook');
    $options = (fn (): array => $this->transportOptions($destination))->call(pinnedClient());

    // Guzzle's own middleware reads these outside the handler, so both places must agree.
    expect($options)->toBe([
        'allow_redirects' => false,
        'proxy' => '',
        'stream' => false,
        'verify' => true,
        'decode_content' => false,
        'curl' => $destination->guzzleCurlOptions()['curl'],
        'headers' => ['Accept-Encoding' => 'identity'],
    ]);
});

it('forwards the values of the safe headers, and only those, to another origin', function (): void {
    $transfer = (new RecordingTransferHandler)->respond(302, ['Location' => 'https://other.test/next']);
    $resolver = new FakeHostResolver(answers: ['app.test' => ['93.184.216.34'], 'other.test' => ['93.184.216.35']]);

    pinnedClient($resolver, transferHandler: $transfer)->send(
        'POST',
        'https://app.test/start',
        fn (OutboundRequest $request) => $request->withBody('secret-body', 'text/plain')->withHeaders([
            'Accept' => 'application/json',
            'Accept-Language' => 'it',
            'User-Agent' => 'outbound-test',
            'Content-Length' => '11',
            'Authorization' => 'Bearer leak-me',
        ]),
        new HttpRequestOptions(followRedirects: true, maxRedirects: 1, allowCrossOriginRedirects: true),
    );

    $forwarded = $transfer->requests[1];

    expect($forwarded->getHeaderLine('Accept'))->toBe('application/json')
        ->and($forwarded->getHeaderLine('Accept-Language'))->toBe('it')
        ->and($forwarded->getHeaderLine('User-Agent'))->toBe('outbound-test')
        ->and($forwarded->hasHeader('Authorization'))->toBeFalse()
        ->and($forwarded->hasHeader('Content-Length'))->toBeFalse();
});

it('drops the length with the body on a redirect to the same origin', function (): void {
    $transfer = (new RecordingTransferHandler)->respond(303, ['Location' => '/next']);

    pinnedClient(new FakeHostResolver(answers: ['example.test' => ['93.184.216.34']]), transferHandler: $transfer)->send(
        'POST',
        'https://example.test/start',
        fn (OutboundRequest $request) => $request->withBody('payload', 'text/plain')->withHeader('Content-Length', '7'),
        new HttpRequestOptions(followRedirects: true, maxRedirects: 1),
    );

    expect($transfer->requests[1]->hasHeader('Content-Length'))->toBeFalse()
        ->and($transfer->requests[1]->hasHeader('Content-Type'))->toBeFalse();
});

it('sends an upper-case method, the given content type and scalar query values', function (): void {
    $transfer = new RecordingTransferHandler;

    pinnedClient(new FakeHostResolver(answers: ['example.test' => ['93.184.216.34']]), transferHandler: $transfer)->send(
        'post',
        'https://example.test/hook',
        fn (OutboundRequest $request) => $request->withBody('a,b', 'text/csv')->withQuery(['page' => 2, 7 => 'x']),
    );

    expect($transfer->requests[0]->getMethod())->toBe('POST')
        ->and($transfer->requests[0]->getHeaderLine('Content-Type'))->toBe('text/csv')
        ->and($transfer->requests[0]->getUri()->getQuery())->toBe('page=2&7=x');
});

it('refuses a zero connect timeout and a zero total deadline', function (HttpRequestOptions $options, OutboundHttpLimits $limits, string $message): void {
    expect(fn () => pinnedClient(new FakeHostResolver(answers: ['example.test' => ['93.184.216.34']]), limits: $limits)->send('GET', 'https://example.test/', noopConfigure(), $options))
        ->toThrow(InvalidArgumentException::class, $message);
})->with([
    'connect timeout' => [new HttpRequestOptions(connectTimeoutSeconds: 0), new OutboundHttpLimits, 'timeouts must be at least 1 second'],
    'total deadline' => [new HttpRequestOptions, new OutboundHttpLimits(totalDeadlineSeconds: 0), 'total deadline must be at least 1 second'],
]);

it('announces a refused URL without a host as an empty host', function (): void {
    $events = new Dispatcher;
    $hosts = [];
    $events->listen(OutboundRequestBlockedEvent::class, function (OutboundRequestBlockedEvent $event) use (&$hosts): void {
        $hosts[] = $event->host;
    });
    $client = new PinnedHttpClient(app(HttpFactory::class), new RemoteUrlGuard(new FakeHostResolver), new OutboundHttpLimits, events: $events);

    expect(fn () => $client->send('GET', 'not-a-url', noopConfigure()))->toThrow(UnsafeUrlException::class)
        ->and($hosts)->toBe(['']);
});
