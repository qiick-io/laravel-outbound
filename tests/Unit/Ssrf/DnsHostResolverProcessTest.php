<?php

declare(strict_types=1);

use Qiick\Outbound\Ssrf\DnsHostResolver;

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
