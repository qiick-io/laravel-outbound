<?php

declare(strict_types=1);

use Illuminate\Http\Client\Factory as HttpFactory;
use Qiick\Outbound\Contracts\MetadataPolicyContract;
use Qiick\Outbound\Http\HttpRequestOptions;
use Qiick\Outbound\Http\OutboundHttpLimits;
use Qiick\Outbound\Http\OutboundHttpStackData;
use Qiick\Outbound\Ssrf\UnsafeUrlException;
use Qiick\Outbound\Testing\FakeHostResolver;
use Qiick\Outbound\Testing\FakeOutboundHttpFactory;

it('gives the pinned client the same isolated guard and limits as the caller', function (): void {
    $resolver = new FakeHostResolver(answers: [
        'idp.example.test' => ['10.0.0.12'],
        'public.example.test' => ['93.184.216.34'],
    ]);
    $factory = FakeOutboundHttpFactory::fake([
        'http://idp.example.test/discovery' => HttpFactory::response(['issuer' => 'fixture']),
    ]);
    $limits = new OutboundHttpLimits(maxTimeoutSeconds: 2);
    $privateStack = OutboundHttpStackData::make(
        $resolver, allowPrivateHosts: true, httpsOnly: false, limits: $limits, httpFactory: $factory,
    );
    $publicStack = OutboundHttpStackData::make($resolver);
    $url = 'http://idp.example.test/discovery';
    $configure = static function (): void {};

    expect($privateStack->guard->authorize($url)->pinnedAddress)->toBe('10.0.0.12')
        ->and($privateStack->client->send('GET', $url, $configure, new HttpRequestOptions(timeoutSeconds: 2))->json('issuer'))
        ->toBe('fixture')
        ->and(fn () => $publicStack->guard->authorize('https://idp.example.test/discovery'))->toThrow(UnsafeUrlException::class)
        ->and(fn () => $publicStack->guard->authorize('http://public.example.test/discovery'))->toThrow(UnsafeUrlException::class)
        ->and(fn () => $publicStack->client->send('GET', $url, $configure))->toThrow(UnsafeUrlException::class)
        ->and(fn () => $privateStack->client->send('GET', $url, $configure, new HttpRequestOptions(timeoutSeconds: 3)))
        ->toThrow(InvalidArgumentException::class, 'max_timeout_seconds');
});

it('applies the isolated metadata policy to the outbound guard and pinned client', function (): void {
    $resolver = new FakeHostResolver(answers: [
        'metadata.example.test' => ['10.0.0.12'],
        'receiver.example.test' => ['10.0.0.13'],
        'private.example.test' => ['10.0.0.14'],
    ]);
    $policy = new class implements MetadataPolicyContract
    {
        public function additionalMetadataHosts(): array
        {
            return ['Metadata.Example.Test.', '10.0.0.13'];
        }
    };
    $factory = FakeOutboundHttpFactory::fake();
    $stack = OutboundHttpStackData::make(
        $resolver, allowPrivateHosts: true, httpFactory: $factory, metadataPolicy: $policy,
    );
    $otherStack = OutboundHttpStackData::make($resolver, allowPrivateHosts: true);
    $configure = static function (): void {};

    foreach (['https://metadata.example.test/', 'https://receiver.example.test/', 'https://169.254.169.254/'] as $url) {
        expect(fn () => $stack->guard->authorize($url))->toThrow(UnsafeUrlException::class)
            ->and(fn () => $stack->client->send('GET', $url, $configure))->toThrow(UnsafeUrlException::class);
    }

    $factory->assertNothingSent();
    expect($stack->guard->authorize('https://private.example.test/')->pinnedAddress)->toBe('10.0.0.14')
        ->and($otherStack->guard->authorize('https://metadata.example.test/')->pinnedAddress)->toBe('10.0.0.12');
});

it('refuses built-in metadata destinations when the isolated stack allows private HTTP', function (string $url): void {
    $factory = FakeOutboundHttpFactory::fake();
    $stack = OutboundHttpStackData::make(
        new FakeHostResolver, allowPrivateHosts: true, httpsOnly: false, httpFactory: $factory,
    );
    $configure = static function (): void {};

    expect(fn () => $stack->guard->authorize($url))->toThrow(UnsafeUrlException::class)
        ->and(fn () => $stack->client->send('GET', $url, $configure))->toThrow(UnsafeUrlException::class);
    $factory->assertNothingSent();
})->with([
    'IPv4' => 'http://169.254.169.254/',
    'IPv6' => 'http://[fd00:ec2::254]/',
]);
