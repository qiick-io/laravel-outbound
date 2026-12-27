<?php

declare(strict_types=1);

namespace Qiick\Outbound\Tests\Support;

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Exception\ResponseTransferException;
use GuzzleHttp\Promise\Create as PromiseCreate;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Response as Psr7Response;
use Psr\Http\Message\RequestInterface;
use Qiick\Outbound\Http\PinnedHttpClient;
use Throwable;

/**
 * Innermost transfer handler for {@see PinnedHttpClient}
 * in delivery tests: it records each request with the transport options the
 * pinned client enforced, and answers from a queue (200 when the queue is
 * empty), so a test proves deliveries go through the pinned client.
 */
final class RecordingTransferHandler
{
    /** @var list<RequestInterface> */
    public array $requests = [];

    /** @var list<array<string, mixed>> */
    public array $transportOptions = [];

    /** @var list<Psr7Response|int|array{response: Psr7Response, message: string, previous: ?Throwable}> responses, curl errnos for failures, or a transfer that broke after its status line */
    private array $answers = [];

    /**
     * @param  array<string, string>  $headers
     */
    public function respond(int $status, array $headers = [], string $body = ''): self
    {
        $this->answers[] = new Psr7Response($status, $headers, $body);

        return $this;
    }

    public function failToConnect(): self
    {
        return $this->failWithCurlError(7);
    }

    /**
     * Fail the next request the way curl does, with this errno in the message.
     */
    public function failWithCurlError(int $curlErrno): self
    {
        $this->answers[] = $curlErrno;

        return $this;
    }

    /**
     * Break the next transfer after its status line and part of its body, the
     * way Guzzle does: the exception carries the response.
     */
    public function failAfterResponse(int $status, string $body, string $message, ?Throwable $previous = null): self
    {
        $this->answers[] = ['response' => new Psr7Response($status, [], $body), 'message' => $message, 'previous' => $previous];

        return $this;
    }

    /**
     * @param  array<string, mixed>  $options
     */
    public function __invoke(RequestInterface $request, array $options): PromiseInterface
    {
        $this->requests[] = $request;
        $this->transportOptions[] = $options;
        $answer = array_shift($this->answers) ?? new Psr7Response(200);

        if (is_int($answer)) {
            return PromiseCreate::rejectionFor(new ConnectException("cURL error {$answer}: transfer failed", $request));
        }

        if (is_array($answer)) {
            // Guzzle 8 has a class of its own for this; Guzzle 7 uses RequestException.
            $exceptionClass = class_exists(ResponseTransferException::class) ? ResponseTransferException::class : RequestException::class;

            return PromiseCreate::rejectionFor(new $exceptionClass($answer['message'], $request, $answer['response'], previous: $answer['previous']));
        }

        return PromiseCreate::promiseFor($answer);
    }
}
