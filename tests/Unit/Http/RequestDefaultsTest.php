<?php

declare(strict_types=1);

use Illuminate\Http\Client\Factory as HttpFactory;
use Qiick\Outbound\Http\HttpRequestOptions;
use Qiick\Outbound\Http\OutboundHttpException;
use Qiick\Outbound\Http\OutboundHttpLimits;
use Qiick\Outbound\Http\PinnedHttpClient;
use Qiick\Outbound\Ssrf\RemoteUrlGuard;
use Qiick\Outbound\Testing\FakeHostResolver;
use Qiick\Outbound\Tests\Support\RecordingTransferHandler;

/*
 * The defaults are part of the contract: a product that passes nothing gets
 * these limits.
 */

it('leaves the timeouts and the size to the client and follows no redirects by default', function (): void {
    $options = new HttpRequestOptions;

    expect($options->timeoutSeconds)->toBeNull()
        ->and($options->connectTimeoutSeconds)->toBeNull()
        ->and($options->followRedirects)->toBeFalse()
        ->and($options->maxRedirects)->toBe(0)
        ->and($options->maxResponseBytes)->toBeNull()
        ->and($options->headers)->toBe([])
        ->and($options->allowCrossOriginRedirects)->toBeFalse();
});

it('caps a request at 60 s, 30 s to connect and a 30 s total deadline by default', function (): void {
    $limits = new OutboundHttpLimits;

    expect($limits->maxTimeoutSeconds)->toBe(60)
        ->and($limits->maxConnectTimeoutSeconds)->toBe(30)
        ->and($limits->totalDeadlineSeconds)->toBe(30)
        ->and($limits->maxResponseBytes)->toBeNull();
});

/**
 * Send one GET over a recorded transport that answers with `$bodyBytes` bytes.
 */
function sendWithDefaults(RecordingTransferHandler $transfer, ?HttpRequestOptions $options, HttpRequestOptions $defaultOptions, OutboundHttpLimits $limits = new OutboundHttpLimits, int $bodyBytes = 0): void
{
    $transfer->respond(200, [], str_repeat('a', $bodyBytes));
    $client = new PinnedHttpClient(
        new HttpFactory,
        new RemoteUrlGuard(new FakeHostResolver(answers: ['example.test' => ['93.184.216.34']])),
        $limits,
        defaultOptions: $defaultOptions,
    );
    (new ReflectionProperty($client, 'transferHandler'))->setValue($client, $transfer(...));

    $client->send('GET', 'https://example.test/', static function (): void {}, $options);
}

it('falls back to 5 s, 3 s to connect and 1 MiB when nobody names a value', function (): void {
    $transfer = new RecordingTransferHandler;
    sendWithDefaults($transfer, null, new HttpRequestOptions, bodyBytes: 1_048_576);

    expect($transfer->transportOptions[0]['timeout'])->toBe(5)
        ->and($transfer->transportOptions[0]['connect_timeout'])->toBe(3)
        ->and(fn () => sendWithDefaults($transfer, null, new HttpRequestOptions, bodyBytes: 1_048_577))
        ->toThrow(OutboundHttpException::class, 'Response exceeds max_response_bytes.');
});

it('keeps the configured limits for the values a call does not name', function (): void {
    $transfer = new RecordingTransferHandler;
    $defaults = new HttpRequestOptions(timeoutSeconds: 9, connectTimeoutSeconds: 7, maxResponseBytes: 10);

    sendWithDefaults($transfer, new HttpRequestOptions(followRedirects: true, maxRedirects: 3), $defaults, bodyBytes: 10);
    sendWithDefaults($transfer, new HttpRequestOptions(timeoutSeconds: 4, connectTimeoutSeconds: 2, maxResponseBytes: 11), $defaults, bodyBytes: 11);

    expect(array_column($transfer->transportOptions, 'timeout'))->toBe([9, 4])
        ->and(array_column($transfer->transportOptions, 'connect_timeout'))->toBe([7, 2])
        ->and(fn () => sendWithDefaults($transfer, new HttpRequestOptions(followRedirects: true, maxRedirects: 3), $defaults, bodyBytes: 11))
        ->toThrow(OutboundHttpException::class, 'Response exceeds max_response_bytes.');
});

it('treats the configured response size as a ceiling', function (): void {
    $transfer = new RecordingTransferHandler;
    $limits = new OutboundHttpLimits(maxResponseBytes: 10);

    sendWithDefaults($transfer, new HttpRequestOptions(maxResponseBytes: 10), new HttpRequestOptions, $limits, 10);

    expect(fn () => sendWithDefaults($transfer, new HttpRequestOptions(maxResponseBytes: 11), new HttpRequestOptions, $limits))
        ->toThrow(InvalidArgumentException::class, 'Outbound response limit exceeds configured max_response_bytes.')
        ->and($transfer->requests)->toHaveCount(1)
        ->and(fn () => sendWithDefaults(new RecordingTransferHandler, null, new HttpRequestOptions, $limits, 11))
        ->toThrow(OutboundHttpException::class, 'Response exceeds max_response_bytes.');
});
