<?php

declare(strict_types=1);

namespace Qiick\Outbound\Ssrf;

use Closure;

/**
 * Override system calls for one resolver test. All other tests and production
 * code reach the native functions.
 */
final class DnsProcessFunctionsFake
{
    /** @var array<string, Closure> */
    public static array $calls = [];

    /**
     * @param  array<string, Closure>  $calls
     */
    public static function during(array $calls, Closure $test): void
    {
        self::$calls = $calls;

        try {
            $test();
        } finally {
            self::$calls = [];
        }
    }
}

function function_exists(string $function): bool
{
    return (DnsProcessFunctionsFake::$calls[__FUNCTION__] ?? \function_exists(...))($function);
}

function tmpfile(): mixed
{
    return (DnsProcessFunctionsFake::$calls[__FUNCTION__] ?? \tmpfile(...))();
}

function proc_open(mixed $command, array $descriptors, mixed &$pipes, array $options = []): mixed
{
    if (isset(DnsProcessFunctionsFake::$calls[__FUNCTION__])) {
        return (DnsProcessFunctionsFake::$calls[__FUNCTION__])($command, $descriptors, $pipes, $options);
    }

    return \proc_open($command, $descriptors, $pipes, options: $options);
}

function proc_get_status(mixed $process): array
{
    return (DnsProcessFunctionsFake::$calls[__FUNCTION__] ?? \proc_get_status(...))($process);
}

function proc_terminate(mixed $process, int $signal): bool
{
    return (DnsProcessFunctionsFake::$calls[__FUNCTION__] ?? \proc_terminate(...))($process, $signal);
}

function proc_close(mixed $process): int
{
    return (DnsProcessFunctionsFake::$calls[__FUNCTION__] ?? \proc_close(...))($process);
}

function hrtime(bool $asNumber): int|float|array|false
{
    return (DnsProcessFunctionsFake::$calls[__FUNCTION__] ?? \hrtime(...))($asNumber);
}

function usleep(int $microseconds): void
{
    (DnsProcessFunctionsFake::$calls[__FUNCTION__] ?? \usleep(...))($microseconds);
}

function dns_get_record(string $host, int $type): array|false
{
    return (DnsProcessFunctionsFake::$calls[__FUNCTION__] ?? \dns_get_record(...))($host, $type);
}
