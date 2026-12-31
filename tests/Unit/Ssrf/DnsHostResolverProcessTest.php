<?php

declare(strict_types=1);

use Qiick\Outbound\Ssrf\DnsHostResolver;
use Qiick\Outbound\Ssrf\DnsProcessFunctionsFake;

require_once __DIR__.'/../../Support/DnsProcessFunctions.php';

/**
 * Exercise the real child lifecycle with deterministic PHP fixtures. The
 * child runs locally and never calls the network.
 *
 * @return list<string>|null
 */
function runDnsLookupFixture(string $code, float $seconds): ?array
{
    return runDnsLookupCommand([PHP_BINARY, '-n', '-r', $code], $seconds);
}

/**
 * @param  list<string>  $command
 * @return list<string>|null
 */
function runDnsLookupCommand(array $command, float $seconds): ?array
{
    $resolver = new DnsHostResolver;

    return (function (array $command, float $seconds): ?array {
        return $this->runLookup($command, $seconds);
    })->call($resolver, $command, $seconds);
}

it('passes the hostname as a separate argument to the isolated CLI helper', function (): void {
    $resolver = new DnsHostResolver(runProcess: function (array $command, float $seconds): ?array {
        expect(array_slice($command, 0, 3))->toBe([PHP_BINARY, '-n', '-r'])
            ->and(array_slice($command, 4))->toBe([
                '--',
                dirname(__DIR__, 3).'/src/Contracts/HostResolverContract.php',
                dirname(__DIR__, 3).'/src/Ssrf/DnsHostResolver.php',
                'example.test',
            ])
            ->and($seconds)->toBe(2.0);

        $fakeDns = <<<'PHP'
            namespace Qiick\Outbound\Ssrf {
                function dns_get_record(string $host, int $type): array {
                    return $host === 'example.test' && $type === (DNS_A | DNS_AAAA)
                        ? [['ip' => '93.184.216.34'], ['ipv6' => '2001:db8::1']]
                        : throw new \RuntimeException('Unexpected DNS lookup');
                }
            }
            PHP;
        $command[3] = $fakeDns.' namespace { '.$command[3].' }';

        return runDnsLookupCommand($command, $seconds);
    });

    expect($resolver->resolveWithin('example.test', 2.0))->toBe(['93.184.216.34', '2001:db8::1']);
});

it('reads the DNS helper result when it finishes within the deadline', function (): void {
    expect(runDnsLookupFixture('echo json_encode(["93.184.216.34", "2001:db8::1"]);', 2.0))
        ->toBe(['93.184.216.34', '2001:db8::1']);
});

it('fails closed on an invalid DNS helper result', function (string $result): void {
    expect(fn () => runDnsLookupFixture('echo '.var_export($result, true).';', 2.0))
        ->toThrow(RuntimeException::class, 'The DNS lookup helper returned invalid output.');
})->with(['invalid result', '{"0":"93.184.216.34"}', '["93.184.216.34",7]']);

it('distinguishes a failed DNS helper from an empty answer', function (): void {
    expect(runDnsLookupFixture('echo "[]";', 2.0))->toBe([])
        ->and(fn () => runDnsLookupFixture('fwrite(STDERR, "private diagnostics"); exit(1);', 2.0))
        ->toThrow(RuntimeException::class, 'The DNS lookup helper exited with an error. Check that the PHP CLI is available.');

    expect(fn () => runDnsLookupCommand([__DIR__.'/missing-php-cli'], 2.0))
        ->toThrow(RuntimeException::class, 'DNS lookup helper');
});

it('stops a DNS helper that exceeds the deadline', function (): void {
    $startedAt = hrtime(true);

    expect(runDnsLookupFixture('sleep(4); echo "[]";', 0.1))->toBeNull()
        ->and(hrtime(true) - $startedAt)->toBeLessThan(2_000_000_000);
});

it('closes the configured DNS descriptors and kills the helper at exactly the deadline', function (): void {
    $output = tmpfile();
    $input = tmpfile();
    $process = tmpfile();
    $times = [5_000_000_000, 5_000_000_000, 6_000_000_000, 6_000_000_001];
    $pollIntervals = [];
    $terminationSignals = [];

    DnsProcessFunctionsFake::during([
        'Qiick\\Outbound\\Ssrf\\tmpfile' => static fn () => $output,
        'Qiick\\Outbound\\Ssrf\\proc_open' => static function ($command, array $descriptors, &$pipes, array $options) use ($output, $input, $process) {
            expect($descriptors)->toBe([0 => ['pipe', 'r'], 1 => $output, 2 => $output])
                ->and($options)->toBe(['bypass_shell' => true]);
            $pipes = [$input];

            return $process;
        },
        'Qiick\\Outbound\\Ssrf\\proc_get_status' => static fn (): array => ['running' => true, 'exitcode' => -1],
        'Qiick\\Outbound\\Ssrf\\proc_terminate' => static function ($child, int $signal) use ($process, &$terminationSignals): bool {
            expect($child)->toBe($process);
            $terminationSignals[] = $signal;

            return true;
        },
        'Qiick\\Outbound\\Ssrf\\proc_close' => static function ($child) use ($process): int {
            expect($child)->toBe($process);
            fclose($child);

            return 0;
        },
        'Qiick\\Outbound\\Ssrf\\hrtime' => static function () use (&$times): int {
            return array_shift($times) ?? 6_000_000_001;
        },
        'Qiick\\Outbound\\Ssrf\\usleep' => static function (int $interval) use (&$pollIntervals): void {
            $pollIntervals[] = $interval;
        },
    ], function (): void {
        expect(runDnsLookupFixture('echo "[]";', 1.0))->toBeNull();
    });

    expect($pollIntervals)->toBe([2_000])
        ->and($terminationSignals)->toBe([9])
        ->and(is_resource($input))->toBeFalse()
        ->and(is_resource($output))->toBeFalse()
        ->and(is_resource($process))->toBeFalse();
});

it('reports an unavailable DNS output file before starting a process', function (): void {
    DnsProcessFunctionsFake::during([
        'Qiick\\Outbound\\Ssrf\\tmpfile' => static fn (): bool => false,
        'Qiick\\Outbound\\Ssrf\\proc_open' => static fn (): never => throw new LogicException('Unexpected process'),
    ], function (): void {
        expect(fn () => runDnsLookupFixture('echo "[]";', 1.0))
            ->toThrow(RuntimeException::class, 'Could not open temporary output for the DNS lookup helper.');
    });
});

it('uses a supplied fallback lookup inside a deadline', function (): void {
    DnsProcessFunctionsFake::during([
        'Qiick\\Outbound\\Ssrf\\dns_get_record' => static fn (): bool => false,
        'Qiick\\Outbound\\Ssrf\\proc_open' => static fn (): never => throw new LogicException('Unexpected process'),
    ], function (): void {
        $resolver = new DnsHostResolver(getHostByNameL: static fn (): array => ['93.184.216.34']);

        expect($resolver->resolveWithin('example.test', 1.0))->toBe(['93.184.216.34']);
    });
});

it('says whether the lookup helper can start, which a supplied lookup never needs', function (): void {
    expect((new DnsHostResolver)->canStartLookupHelper())->toBeTrue();

    DnsProcessFunctionsFake::during([
        'Qiick\\Outbound\\Ssrf\\function_exists' => static fn (string $function): bool => $function !== 'proc_open',
    ], function (): void {
        expect((new DnsHostResolver)->canStartLookupHelper())->toBeFalse()
            ->and((new DnsHostResolver(getHostByNameL: static fn (): array => []))->canStartLookupHelper())->toBeTrue();
    });
});
