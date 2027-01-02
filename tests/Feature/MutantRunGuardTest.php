<?php

declare(strict_types=1);

use Symfony\Component\Process\Process;

it('gives each slow delivery mutation target a dedicated full CI shard', function (int $shard, string $path): void {
    $process = new Process(['bash', 'scripts/mutate-per-class.sh'], dirname(__DIR__, 2), [
        'MUTATE_SCOPE' => 'all',
        'MUTATE_SHARD' => "{$shard}/10",
        'PEST_BINARY' => '/usr/bin/true',
    ]);
    $process->mustRun();

    expect($process->getOutput())->toContain("==> mutate {$path} ", "==> shard {$shard}/10 ran 1 source file(s)");
})->with([
    'delivery coordinator' => [1, 'src/Delivery/WebhookDeliveryCoordinator.php'],
    'database delivery store' => [2, 'src/Delivery/DatabaseDeliveryStore.php'],
]);

/*
 * scripts/pest-mutate.sh must refuse a score from mutants that met no test. A stub stands in for
 * Pest: it logs mutant runs as tests/mutant-process.php does and prints Pest's coloured summary.
 */

it('refuses a mutation score only when a mutant ran no test', function (array $loggedRuns, int $pestExitCode, int $exitCode, string $error): void {
    $stub = tempnam(sys_get_temp_dir(), 'pest-stub');
    file_put_contents($stub, implode("\n", [
        '#!/usr/bin/env bash',
        ...array_map(fn (string $line): string => "echo {$line} >> \"\$MUTANT_RUN_LOG\"", $loggedRuns),
        'printf "  \x1b[90mMutations:\x1b[39m \x1b[31;1m1 untested\x1b[39;22m\x1b[90m,\x1b[39m 4 uncovered\x1b[90m,\x1b[39m \x1b[32;1m2 tested\x1b[39;22m\n"',
        "exit {$pestExitCode}",
    ]));
    chmod($stub, 0700);

    try {
        $process = new Process(['bash', 'scripts/pest-mutate.sh', '--mutate'], dirname(__DIR__, 2), ['PEST_BINARY' => $stub]);
        $process->run();

        expect($process->getExitCode())->toBe($exitCode)
            ->and($process->getOutput())->toContain('Mutations:')
            ->and($process->getErrorOutput())->toBe($error === '' ? '' : "::error::{$error}: the score is not real.\n");
    } finally {
        unlink($stub);
    }
})->with([
    'every mutant ran tests' => [['started', 'started', 'started'], 0, 0, ''],
    'the score is too low' => [['started', 'started', 'started'], 1, 1, ''],
    'one mutant ran no test' => [['started', 'started', 'empty', 'started'], 0, 1, 'Of 3 mutants, 1 ran no test and 0 never started'],
    'one mutant never started' => [['started', 'started'], 0, 1, 'Of 3 mutants, 0 ran no test and 1 never started'],
]);

it('counts a mutant that ran out of time as not killed', function (string $summary, int $exitCode, string $error): void {
    $stub = tempnam(sys_get_temp_dir(), 'pest-stub');
    file_put_contents($stub, implode("\n", [
        '#!/usr/bin/env bash',
        'for run in {1..20}; do echo started >> "$MUTANT_RUN_LOG"; done',
        "echo '  Mutations: {$summary}'",
    ]));
    chmod($stub, 0700);

    try {
        $process = new Process(['bash', 'scripts/pest-mutate.sh', '--mutate', '--min=95'], dirname(__DIR__, 2), ['PEST_BINARY' => $stub]);
        $process->run();

        expect($process->getExitCode())->toBe($exitCode)
            ->and($process->getErrorOutput())->toBe($error);
    } finally {
        unlink($stub);
    }
})->with([
    'enough kills without it' => ['1 timeout, 19 tested', 0, ''],
    'too few kills without it' => ['2 timeout, 18 tested', 1, "::error::Only 18 of 20 mutants were killed by a test, below 95%. 2 ran out of time, which Pest counts as killed.\n"],
]);

it('refuses a run that left files in the Laravel app every mutant shares', function (): void {
    $directory = sys_get_temp_dir().'/mutant-guard-'.bin2hex(random_bytes(4));
    $config = "{$directory}/vendor/orchestra/testbench-core/laravel/config";
    mkdir($config, recursive: true);
    file_put_contents("{$directory}/pest", "#!/usr/bin/env bash\ntouch '{$config}/left.php'\n");
    chmod("{$directory}/pest", 0700);

    try {
        $process = new Process(['bash', dirname(__DIR__, 2).'/scripts/pest-mutate.sh', '--mutate'], $directory, ['PEST_BINARY' => "{$directory}/pest"]);
        $process->run();

        expect($process->getExitCode())->toBe(1)
            ->and($process->getErrorOutput())->toContain("::error::A mutant left files in Testbench's Laravel app", '> config/left.php');
    } finally {
        (new Process(['rm', '-r', $directory]))->mustRun();
    }
});

it('runs the baseline in a package with more source paths than a pipe holds', function (): void {
    $directory = sys_get_temp_dir().'/mutant-guard-'.bin2hex(random_bytes(4));
    mkdir("{$directory}/src", recursive: true);
    file_put_contents("{$directory}/pest", "#!/usr/bin/env bash\necho \"\$PEST_MUTATION_TESTING\"\n");
    chmod("{$directory}/pest", 0700);

    // About 200 KB of paths: a reader that stops after the first one breaks the pipe.
    foreach (range(1000, 1999) as $number) {
        touch("{$directory}/src/{$number}".str_repeat('a', 180).'.php');
    }

    try {
        $process = new Process(['bash', dirname(__DIR__, 2).'/scripts/pest-mutate.sh', '--baseline'], $directory, ['PEST_BINARY' => "{$directory}/pest"]);
        $process->run();

        expect($process->getExitCode())->toBe(0)
            ->and($process->getErrorOutput())->toBe('')
            ->and($process->getOutput())->toContain('/src/1000a');
    } finally {
        (new Process(['rm', '-r', $directory]))->mustRun();
    }
});
