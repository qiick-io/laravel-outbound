<?php

declare(strict_types=1);

use Pest\Mutate\Support\StreamWrapper;
use PHPUnit\Event\Facade;
use PHPUnit\Event\TestRunner\ExecutionStarted;
use PHPUnit\Event\TestRunner\ExecutionStartedSubscriber;

/*
 * Prepares a process that Pest starts for one mutant; any other test run skips this file.
 *
 * Pest counts every failed process as a killed mutant, so scripts/pest-mutate.sh needs proof that the
 * tests met the mutant and could have passed.
 */

if (getenv('PEST_MUTATION_TESTING') === false) {
    return;
}

$logMutantRun = static function (string $line): void {
    $mutantRunLog = getenv('MUTANT_RUN_LOG');

    if ($mutantRunLog !== false) {
        file_put_contents($mutantRunLog, $line."\n", FILE_APPEND | LOCK_EX);
    }
};

$logMutantRun('started');

Facade::instance()->registerSubscriber(new readonly class($logMutantRun) implements ExecutionStartedSubscriber
{
    public function __construct(private Closure $logMutantRun) {}

    public function notify(ExecutionStarted $event): void
    {
        if ($event->testSuite()->count() === 0) {
            ($this->logMutantRun)('empty');
        }

        // Pest swaps the mutant in with a wrapper around every file. Only loading the mutated file needs
        // it. Afterwards it breaks ZIP archives, broken symlinks and proc_open(), and a test that uses
        // them would fail for every mutant.
        require_once (string) getenv('PEST_MUTATION_TESTING');
        StreamWrapper::disable();
    }
});
