<?php

declare(strict_types=1);

use Monolog\Formatter\JsonFormatter;
use Monolog\Handler\StreamHandler;
use Monolog\Logger;
use Qiick\Outbound\Http\HttpRequestOptions;
use Qiick\Outbound\Http\OutboundRequest;
use Qiick\Outbound\Http\PinnedHttpClient;
use Qiick\Outbound\Laravel\OutboundServiceProvider;
use Qiick\Outbound\Models\WebhookDelivery;
use Qiick\Outbound\Models\WebhookEndpoint;
use Qiick\Outbound\Models\WebhookEndpointSecret;
use Qiick\Outbound\Ssrf\AuthorizedDestination;
use Qiick\Outbound\Webhooks\SignedWebhook;
use Qiick\Outbound\Webhooks\WebhookException;
use Qiick\Outbound\Webhooks\WebhookIdClaim;
use Qiick\Outbound\Webhooks\WebhookSecret;
use Qiick\Outbound\Webhooks\WebhookSigningSet;
use Symfony\Component\VarDumper\Cloner\VarCloner;
use Symfony\Component\VarDumper\Dumper\CliDumper;
use Symfony\Component\VarDumper\VarDumper;

/** @return array<string, object> */
function wireDiagnosticHolders(string $marker): array
{
    $headers = ['Authorization' => 'Bearer '.$marker];
    $secret = WebhookSecret::parse('whsec_'.base64_encode(str_pad($marker, 32, 'k')));

    return [
        'secret' => $secret,
        'set' => new WebhookSigningSet(['public-secret-id' => $secret]),
        'request' => (new OutboundRequest)->withHeaders($headers)->withQuery(['token' => $marker])->withBody($marker),
        'options' => new HttpRequestOptions(headers: $headers),
        'destination' => new AuthorizedDestination('https://hooks.example.test/'.$marker, 'hooks.example.test', 443, '93.184.216.34', '::93.184.216.34:443'),
        'signed' => new SignedWebhook($marker, [
            'webhook-id' => 'msg_diagnostics',
            'webhook-timestamp' => '1700000000',
            'webhook-signature' => 'v1,'.$marker,
        ]),
        'claim' => new WebhookIdClaim('scope', 'msg_diagnostics', $marker),
    ];
}

/** @return array{endpoint: WebhookEndpoint, secret: WebhookEndpointSecret, delivery: WebhookDelivery} */
function modelDiagnosticHolders(string $marker): array
{
    $endpoint = new WebhookEndpoint(['name' => 'Receiver', 'url' => 'https://hooks.example.test/'.$marker.'/old']);
    $endpoint->syncOriginal();
    $endpoint->url = 'https://hooks.example.test/'.$marker.'/current';
    $endpoint->headers = ['Authorization' => 'Bearer '.$marker];
    $endpoint->syncChanges();

    return [
        'endpoint' => $endpoint,
        'secret' => (new WebhookEndpointSecret)->useSecret(WebhookSecret::parse('whsec_'.base64_encode(str_pad($marker, 32, 'k')))),
        'delivery' => (new WebhookDelivery)->usePayload($marker),
    ];
}

it('keeps secrets out of outbound diagnostic dumps', function (): void {
    $marker = 'diagnostics-dump-token';
    $wireHolders = wireDiagnosticHolders($marker);
    $modelHolders = modelDiagnosticHolders($marker);
    $holders = [$wireHolders, $modelHolders];
    // var_export still inspects the frozen public wire properties directly.
    $opaqueWireHolders = array_intersect_key($wireHolders, array_flip(['secret', 'set', 'request']));
    $symfonyDump = (new CliDumper)->dump((new VarCloner)->cloneVar($holders), true);

    ob_start();

    try {
        var_dump($holders);
        $nativeDump = (string) ob_get_contents();
    } finally {
        ob_end_clean();
    }

    expect($nativeDump)->toContain('Receiver')->not->toContain($marker)
        ->and($symfonyDump)->toContain('Receiver')->not->toContain($marker)
        ->and(print_r($holders, true))->not->toContain($marker)
        ->and(var_export($opaqueWireHolders, true))->not->toContain($marker);

    foreach (['headers' => $modelHolders['endpoint'], 'secret' => $modelHolders['secret'], 'payload' => $modelHolders['delivery']] as $column => $model) {
        $envelope = $model->getAttributes()[$column];
        expect($nativeDump)->not->toContain($envelope)
            ->and($symfonyDump)->not->toContain($envelope);
    }
});

it('redacts dump output when the dump handler already has a cloner', function (): void {
    // Laravel creates and captures its cloner before package providers register.
    $cloner = new VarCloner([]);
    $dumper = new CliDumper;
    $handler = static function (mixed $value) use ($cloner, $dumper): void {
        echo $dumper->dump($cloner->cloneVar($value), true);
    };
    $previousHandler = VarDumper::setHandler($handler);
    $marker = 'diagnostics-handler-token';
    $holders = wireDiagnosticHolders($marker);

    ob_start();

    try {
        (new OutboundServiceProvider($this->app))->register();
        dump($holders);
        $output = (string) ob_get_contents();
    } finally {
        ob_end_clean();
        $registeredHandler = VarDumper::setHandler($previousHandler);
    }

    expect($registeredHandler)->toBe($handler)
        ->and($output)->toContain('hooks.example.test', 'msg_diagnostics')->not->toContain($marker);
});

it('preserves an existing dump handler registered as an array callable', function (): void {
    $handler = [new class
    {
        public function display(string $value): void
        {
            echo $value;
        }
    }, 'display'];
    $previousHandler = VarDumper::setHandler($handler);

    ob_start();

    try {
        (new OutboundServiceProvider($this->app))->register();
        dump('Intentional custom dump output');
        $output = (string) ob_get_contents();
    } finally {
        ob_end_clean();
        $registeredHandler = VarDumper::setHandler($previousHandler);
    }

    expect($registeredHandler)->toBe($handler)
        ->and($output)->toBe('Intentional custom dump output');
});

it('redacts and refuses serialization with a secret in any Eloquent attribute store', function (string $store): void {
    $endpoint = new WebhookEndpoint;
    // Populate only this store so the check cannot pass because another copy is present.
    (new ReflectionProperty($endpoint, $store))->setValue($endpoint, [
        'name' => 'Visible receiver',
        'url' => 'https://hooks.example.test/diagnostics-store-token',
    ]);

    expect($endpoint->__debugInfo()["\0*\0".$store])->toBe(['name' => 'Visible receiver'])
        ->and(fn () => serialize($endpoint))->toThrow(LogicException::class, 'A webhook model with sensitive attributes must be serialized by reference.');
})->with(['attributes', 'original', 'changes', 'previous', 'classCastCache', 'attributeCastCache']);

it('keeps secrets out of outbound diagnostic serialization and preserves deliberate access', function (): void {
    $marker = 'diagnostics-serial-token';
    $options = new HttpRequestOptions(headers: ['Authorization' => $marker]);
    $destination = new AuthorizedDestination(normalizedUrl: 'https://hooks.example.test/'.$marker, host: 'hooks.example.test', port: 443, pinnedAddress: '93.184.216.34', curlConnectToEntry: '::93.184.216.34:443');
    $signed = new SignedWebhook(rawBody: $marker, headers: [
        'webhook-id' => 'msg_diagnostics',
        'webhook-timestamp' => '1700000000',
        'webhook-signature' => 'v1,'.$marker,
    ]);
    $claim = new WebhookIdClaim(scope: 'scope', webhookId: 'msg_diagnostics', token: $marker);
    $models = modelDiagnosticHolders($marker);

    expect($options->headers ?? null)->toBe(['Authorization' => $marker])
        ->and($destination->normalizedUrl ?? null)->toBe('https://hooks.example.test/'.$marker)
        ->and($signed->rawBody ?? null)->toBe($marker)
        ->and($signed->headers['webhook-signature'] ?? null)->toBe('v1,'.$marker)
        ->and($claim->token ?? null)->toBe($marker)
        ->and($models['endpoint']->url)->toBe('https://hooks.example.test/'.$marker.'/current')
        ->and($models['endpoint']->headers)->toBe(['Authorization' => 'Bearer '.$marker])
        ->and($models['delivery']->payload)->toBe($marker)
        ->and(unserialize(serialize(new WebhookEndpoint)))->toBeInstanceOf(WebhookEndpoint::class);

    foreach ([
        [$options, 'headers', 'array'],
        [$destination, 'normalizedUrl', 'string'],
        [$signed, 'rawBody', 'string'],
        [$signed, 'headers', 'array'],
        [$claim, 'token', 'string'],
    ] as [$holder, $name, $type]) {
        $property = new ReflectionProperty($holder, $name);
        expect($property->isPublic())->toBeTrue()
            ->and($property->isReadOnly())->toBeTrue()
            ->and($property->isPromoted())->toBeTrue()
            ->and((string) $property->getType())->toBe($type)
            ->and(get_object_vars($holder))->toHaveKey($name);
    }

    $holders = [...wireDiagnosticHolders($marker), ...array_values($models)];
    expect(json_encode($holders, JSON_THROW_ON_ERROR))->toContain('Receiver', 'msg_diagnostics')->not->toContain($marker);

    foreach ([[$options, ['headers']], [$destination, ['normalizedUrl']], [$signed, ['rawBody', 'headers']], [$claim, ['token']]] as [$holder, $sensitiveProperties]) {
        $safeProperties = array_diff_key(get_object_vars($holder), array_flip($sensitiveProperties));
        expect($holder->__debugInfo())->toBe($safeProperties)
            ->and(json_encode($holder, JSON_THROW_ON_ERROR))->toBe(json_encode((object) $safeProperties, JSON_THROW_ON_ERROR));
    }

    foreach ($holders as $holder) {
        expect(fn () => serialize($holder))->toThrow(Exception::class);
    }
});

it('keeps secrets out of outbound diagnostic exception arguments', function (): void {
    $marker = 'diagnostics-trace-token';
    $previousSetting = ini_get('zend.exception_ignore_args');
    ini_set('zend.exception_ignore_args', '0');

    try {
        $endpoint = new WebhookEndpoint;
        $operations = [
            [WebhookException::class, static fn () => WebhookSecret::__set_state(['key' => $marker])],
            [InvalidArgumentException::class, static fn () => (new OutboundRequest)->withHeader('Host', $marker)],
            [JsonException::class, static fn () => $endpoint->headers = ['Authorization' => $marker."\xff"]],
        ];

        foreach ($operations as [$expectedException, $operation]) {
            $exception = null;

            try {
                $operation();
            } catch (Throwable $failure) {
                $exception = $failure;
            }

            expect($exception)->toBeInstanceOf($expectedException);
            $frames = array_slice($exception->getTrace(), 0, 4);
            expect(var_export(array_column($frames, 'args'), true))->toContain(SensitiveParameterValue::class)->not->toContain($marker)
                ->and($exception->getMessage())->not->toContain($marker)
                ->and($exception->getPrevious())->toBeNull();
        }

        $client = app(PinnedHttpClient::class);
        $configure = static function (OutboundRequest $request) use ($marker): void {
            $request->withBody($marker);

            throw new RuntimeException('Request configuration failed.');
        };

        try {
            $client->send('POST', 'https://hooks.example.test/'.$marker, $configure);
            test()->fail('Expected the configure callback to stop the request.');
        } catch (RuntimeException $exception) {
            $sendFrame = $exception->getTrace()[1];
            expect($sendFrame['function'])->toBe('send')
                ->and($sendFrame['args'][1])->toBeInstanceOf(SensitiveParameterValue::class)
                ->and($sendFrame['args'][2])->toBeInstanceOf(SensitiveParameterValue::class)
                ->and(var_export($exception->getTrace()[0]['args'], true))->not->toContain($marker);
        }
    } finally {
        ini_set('zend.exception_ignore_args', (string) $previousSetting);
    }
});

it('keeps secrets out of outbound diagnostic logging context', function (): void {
    $marker = 'diagnostics-log-token';
    $stream = fopen('php://memory', 'w+');
    $handler = (new StreamHandler($stream))->setFormatter(new JsonFormatter);
    $logger = new Logger('outbound', [$handler]);

    $logger->info('Webhook attempt', [
        'wire' => wireDiagnosticHolders($marker),
        'models' => modelDiagnosticHolders($marker),
        'endpoint_host' => 'hooks.example.test',
        'delivery_status' => 'pending',
    ]);
    rewind($stream);

    expect(stream_get_contents($stream))->toContain('Webhook attempt', 'hooks.example.test', 'pending')->not->toContain($marker);
});
