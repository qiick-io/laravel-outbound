<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\Facades\DB;
use Qiick\Outbound\Delivery\WebhookDeliveryCoordinator;
use Qiick\Outbound\Enums\WebhookDeliveryStatusEnum;
use Qiick\Outbound\Http\OutboundHttpLimits;
use Qiick\Outbound\Http\PinnedHttpClient;
use Qiick\Outbound\Models\WebhookDelivery;
use Qiick\Outbound\Models\WebhookDeliveryAttempt;
use Qiick\Outbound\Models\WebhookEndpoint;
use Qiick\Outbound\Ssrf\RemoteUrlGuard;
use Qiick\Outbound\Testing\FakeHostResolver;
use Qiick\Outbound\Tests\Support\RecordingTransferHandler;
use Qiick\Outbound\Webhooks\SecretRotator;
use Qiick\Outbound\Webhooks\WebhookMessage;

/*
 * Use real server connections to check that workers stay within the
 * endpoint cap and persist every result even when claims and results overlap.
 */

it('sends and records every delivery exactly once with parallel workers', function (int $workerCount, int $endpointCount, int $deliveriesPerEndpoint, int $concurrency): void {
    CarbonImmutable::setTestNow('2026-11-23 10:00:00');
    $sendLog = tempnam(sys_get_temp_dir(), 'outbound-sends-');
    $endpointNames = range(1, $endpointCount);
    $deliveryCount = $endpointCount * $deliveriesPerEndpoint;
    $resolverAnswers = [];

    foreach ($endpointNames as $endpointName) {
        $resolverAnswers["{$endpointName}.example.com"] = ['93.184.216.34'];
    }

    $transfer = new RecordingTransferHandler;
    app()->instance(PinnedHttpClient::class, PinnedHttpClient::forTesting(
        new HttpFactory,
        new RemoteUrlGuard(new FakeHostResolver(answers: $resolverAnswers)),
        app(OutboundHttpLimits::class),
        null,
        function ($request, array $options) use ($transfer, $sendLog) {
            $startedAt = hrtime(true);
            usleep(5_000);
            file_put_contents($sendLog, sprintf("%s %s %d %d\n", $request->getUri()->getHost(), $request->getHeaderLine('webhook-id'), $startedAt, hrtime(true)), FILE_APPEND | LOCK_EX);
            $transfer->respond(200, ['X-Request-Id' => 'parallel-test']);

            return $transfer($request, $options);
        },
    ));

    foreach ($endpointNames as $endpointName) {
        $endpoint = (new WebhookEndpoint)->forceFill(['url' => "https://{$endpointName}.example.com/receive", 'max_concurrency' => $concurrency]);
        $endpoint->save();
        $endpoint->subscriptions()->create(['event_type' => 'invoice.paid']);
        app(SecretRotator::class)->issue($endpoint);
    }

    foreach (range(1, $deliveriesPerEndpoint) as $messageNumber) {
        app(WebhookDeliveryCoordinator::class)->dispatch(new WebhookMessage("msg_{$messageNumber}", 'invoice.paid', new DateTimeImmutable('2026-11-23 09:59:00'), []));
    }

    // The workers are other processes: they only see committed rows.
    $connection = DB::connection();

    while ($connection->transactionLevel() > 0) {
        $connection->commit();
    }

    // Drop the socket before forking so each worker can exit normally.
    DB::disconnect();

    try {
        $workerIds = [];

        for ($workerNumber = 0; $workerNumber < $workerCount; $workerNumber++) {
            $workerId = pcntl_fork();

            if ($workerId === 0) {
                runForkedWorker($deliveryCount);
            }

            expect($workerId)->toBeGreaterThan(0);
            $workerIds[] = $workerId;
        }

        $workerExitCodes = [];

        foreach ($workerIds as $workerId) {
            pcntl_waitpid($workerId, $workerStatus);
            $workerExitCodes[] = pcntl_wifexited($workerStatus) ? pcntl_wexitstatus($workerStatus) : -1;
        }

        expect(array_unique($workerExitCodes))->toBe([0]);
        $sendsByHost = [];
        $sendKeys = [];

        foreach (array_filter(explode("\n", (string) file_get_contents($sendLog))) as $sendLine) {
            [$host, $messageId, $startedAt, $endedAt] = explode(' ', $sendLine);
            $sendKeys[] = "$host/$messageId";
            $sendsByHost[$host][] = [(int) $startedAt, 1];
            $sendsByHost[$host][] = [(int) $endedAt, -1];
        }

        foreach ($sendsByHost as $boundaries) {
            sort($boundaries);
            $inFlight = 0;
            $peak = 0;

            foreach ($boundaries as [, $change]) {
                $inFlight += $change;
                $peak = max($peak, $inFlight);
            }

            expect($peak)->toBeLessThanOrEqual($concurrency);
        }

        expect($sendKeys)->toHaveCount($deliveryCount)
            ->and(array_unique($sendKeys))->toHaveCount($deliveryCount)
            ->and($sendsByHost)->toHaveCount($endpointCount)
            ->and(WebhookDeliveryAttempt::query()->where('receiver_request_id', 'parallel-test')->count())->toBe($deliveryCount)
            ->and(WebhookDeliveryAttempt::query()->count())->toBe($deliveryCount)
            ->and(WebhookDelivery::query()->where('status', WebhookDeliveryStatusEnum::Delivered->value)->count())->toBe($deliveryCount);
    } finally {
        @unlink($sendLog);
        WebhookDeliveryAttempt::query()->delete();
        WebhookDelivery::query()->delete();
        DB::table('webhook_endpoint_secrets')->delete();
        DB::table('webhook_subscriptions')->delete();
        DB::table('webhook_endpoints')->delete();
        CarbonImmutable::setTestNow();
    }
})->with([
    'one slot per endpoint' => [2, 6, 2, 1],
    'contended claims and results' => [6, 3, 60, 4],
])->skip(
    fn (): bool => ! function_exists('pcntl_fork') || DB::connection()->getDriverName() === 'sqlite',
    'Needs pcntl and a server database shared by two processes.',
);

/**
 * Allow busy endpoints to make progress while bounding a regression run.
 */
function runForkedWorker(int $deliveryCount): never
{
    $coordinator = app(WebhookDeliveryCoordinator::class);
    $deadline = microtime(true) + 10;

    do {
        $coordinator->work(18);

        if (WebhookDeliveryAttempt::query()->count() === $deliveryCount) {
            exit(0);
        }

        usleep(2_000);
    } while (microtime(true) < $deadline);

    exit(0);
}
