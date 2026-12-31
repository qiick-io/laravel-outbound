<?php

declare(strict_types=1);

namespace Qiick\Outbound\Ssrf;

use Closure;
use Qiick\Outbound\Contracts\HostResolverContract;
use RuntimeException;

/**
 * System DNS HostResolverContract (A + AAAA, then gethostbynamel). Production default;
 * unit tests inject FakeHostResolver or seam closures — never call live DNS from Pest.
 *
 * @api
 */
final class DnsHostResolver implements HostResolverContract
{
    private const NANOSECONDS_PER_SECOND = 1_000_000_000;

    /** @var Closure(string, int): mixed */
    private readonly Closure $dnsGetRecord;

    /** @var Closure(string): mixed */
    private readonly Closure $getHostByNameL;

    private readonly bool $hasCustomLookup;

    /** @var Closure(list<string>, float): (list<string>|null) */
    private readonly Closure $runProcess;

    /**
     * @param  (Closure(string, int): mixed)|null  $dnsGetRecord  defaults to dns_get_record()
     * @param  (Closure(string): mixed)|null  $getHostByNameL  defaults to gethostbynamel()
     * @param  (Closure(list<string>, float): (list<string>|null))|null  $runProcess  seam for testing the CLI helper
     */
    public function __construct(?Closure $dnsGetRecord = null, ?Closure $getHostByNameL = null, ?Closure $runProcess = null)
    {
        // dns_get_record() warns when the lookup fails, and Laravel turns a
        // warning into an exception: a failed lookup is no answer instead.
        $this->dnsGetRecord = $dnsGetRecord ?? static fn (string $host, int $type): mixed => @dns_get_record($host, $type);
        $this->getHostByNameL = $getHostByNameL ?? gethostbynamel(...);
        $this->hasCustomLookup = $runProcess === null && ($dnsGetRecord !== null || $getHostByNameL !== null);
        $this->runProcess = $runProcess ?? $this->runLookup(...);
    }

    /**
     * Every A and AAAA answer once, in order; gethostbynamel() only when DNS
     * gave none.
     *
     * @return list<string>
     */
    public function resolve(string $host): array
    {
        $addresses = [];
        $records = ($this->dnsGetRecord)($host, DNS_A | DNS_AAAA);

        foreach (is_array($records) ? $records : [] as $record) {
            $address = is_array($record) ? $record['ip'] ?? $record['ipv6'] ?? null : null;

            if (is_string($address)) {
                $addresses[] = $address;
            }
        }

        if ($addresses === []) {
            $fallback = ($this->getHostByNameL)($host);
            $addresses = is_array($fallback) ? array_filter($fallback, is_string(...)) : [];
        }

        return array_values(array_unique($addresses));
    }

    /**
     * The PHP system resolver blocks independently of PHP and cURL timeouts.
     * Run it in a child that can be stopped while retaining the host's DNS
     * and address lookup configuration.
     *
     * @return list<string>|null null when the deadline expires
     *
     * @throws RuntimeException when the lookup process fails
     *
     * @internal For requests with a transport deadline.
     */
    public function resolveWithin(string $host, float $seconds): ?array
    {
        if ($this->hasCustomLookup) {
            return $this->resolve($host);
        }

        $phpCli = PHP_SAPI === 'cli' ? PHP_BINARY : 'php';
        $lookup = <<<'PHP'
            require $argv[1];
            require $argv[2];
            $resolver = new \Qiick\Outbound\Ssrf\DnsHostResolver();
            echo json_encode($resolver->resolve($argv[3]), JSON_THROW_ON_ERROR);
            PHP;

        return ($this->runProcess)([$phpCli, '-n', '-r', $lookup, '--', dirname(__DIR__).'/Contracts/HostResolverContract.php', __FILE__, $host], $seconds);
    }

    /**
     * Whether {@see resolveWithin()} can start its helper process.
     *
     * @internal For the deploy check.
     */
    public function canStartLookupHelper(): bool
    {
        return $this->hasCustomLookup || function_exists('proc_open');
    }

    /**
     * Keep output in a temporary file so large DNS answers cannot block on a
     * full pipe, and the parent never has to read from a running process.
     *
     * @param  list<string>  $command
     * @return list<string>|null
     */
    private function runLookup(array $command, float $seconds): ?array
    {
        $deadline = hrtime(true) + $seconds * self::NANOSECONDS_PER_SECOND;

        if (! function_exists('proc_open')) {
            throw new RuntimeException('The DNS lookup helper requires proc_open.');
        }

        $output = @tmpfile();

        if ($output === false) {
            throw new RuntimeException('Could not open temporary output for the DNS lookup helper.');
        }

        try {
            $process = @proc_open($command, [0 => ['pipe', 'r'], 1 => $output, 2 => $output], $pipes, options: ['bypass_shell' => true]);

            if ($process === false) {
                throw new RuntimeException('Could not start the DNS lookup helper.');
            }

            fclose($pipes[0]);

            try {
                while (true) {
                    $status = proc_get_status($process);

                    if (hrtime(true) >= $deadline) {
                        if ($status['running']) {
                            // SIGKILL also stops the child when libc is blocked in DNS.
                            proc_terminate($process, 9);
                        }

                        return null;
                    }

                    if (! $status['running']) {
                        break;
                    }

                    // This is a short poll interval, independent of the send deadline.
                    usleep(2_000);
                }

                if ($status['exitcode'] !== 0) {
                    throw new RuntimeException('The DNS lookup helper exited with an error. Check that the PHP CLI is available.');
                }

                rewind($output);
                $addresses = json_decode(stream_get_contents($output) ?: '');
                $resolvedAddresses = is_array($addresses) ? array_filter($addresses, is_string(...)) : [];

                if ($resolvedAddresses !== $addresses) {
                    throw new RuntimeException('The DNS lookup helper returned invalid output.');
                }

                return array_values($resolvedAddresses);
            } finally {
                proc_close($process);
            }
        } finally {
            fclose($output);
        }
    }
}
