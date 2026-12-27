#!/usr/bin/env php
<?php

declare(strict_types=1);

/*
 * Pest as scripts/pest-mutate.sh starts it, with two limits of its mutation plugin moved out of the way.
 */

namespace Pest\Mutate\Repositories {
    /**
     * Replaces the plugin's class, which would load later. A mutant may run 1.2 times as long as the first
     * test run, but that run can be parallel and a surviving mutant runs its tests one after another. It
     * would time out, and Pest counts that as a kill. Five times as long lets it finish and be reported,
     * and the time of one more test lets an endless loop reach the time limit below and fail its test.
     */
    class TelemetryRepository
    {
        private const int PATIENCE = 5;

        private float $initialTestSuiteDuration;

        public function initialTestSuiteDuration(float $duration): void
        {
            $this->initialTestSuiteDuration = $duration;
        }

        public function getInitialTestSuiteDuration(): float
        {
            return $this->initialTestSuiteDuration * self::PATIENCE + \MAXIMUM_TEST_SECONDS;
        }
    }
}

namespace {
    // Pest starts each mutant with this same script and a --filter that names every covering test. PCRE
    // refuses such a regex above about 34 KB, and then no test runs. A filter that long is replaced by one
    // that names the covering test classes: more tests, all of them real.
    const MAXIMUM_FILTER_BYTES = 30_000;
    const MAXIMUM_TEST_SECONDS = 60;

    foreach ($_SERVER['argv'] as $position => $argument) {
        if (str_starts_with($argument, '--filter=') && strlen($argument) > MAXIMUM_FILTER_BYTES) {
            preg_match_all('/(?<=["|])\w+(?=::)/', $argument, $testClasses);
            $_SERVER['argv'][$position] = '--filter="\b('.implode('|', array_unique($testClasses[0])).')::"';
        }
    }

    if (getenv('PEST_MUTATION_TESTING') !== false) {
        // An endless loop then fails the test that met it, instead of the whole process running out of time.
        array_push($_SERVER['argv'], '--enforce-time-limit', '--default-time-limit='.MAXIMUM_TEST_SECONDS, '--fail-on-risky', '--stop-on-risky');

        // Neighbouring mutants often fail the same test, so a mutant runs the last failed tests first.
        if (! getenv('IS_MUTATION_BASELINE')) {
            $_SERVER['argv'][] = '--order-by=defects';
        }
    }

    require dirname(__DIR__).'/vendor/bin/pest';
}
