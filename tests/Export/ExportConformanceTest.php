<?php

declare(strict_types=1);

/**
 * Package export conformance suite, X1–X7 (fleet F37).
 *
 * The package describes its stores once, in the erasure fixture, so the export
 * is proved against the same seeded rows the eraser scrubs. The managed
 * support classes are loaded from tests/Erasure/Support, never through
 * Composer, and every check gets a freshly migrated database from tests/Pest.php.
 */

use Qiick\Outbound\Tests\Export\ExportConformanceRunner;
use Qiick\Standards\Erasure\Support\ErasureFixture;
use Qiick\Standards\Erasure\Support\ErasurePerson;
use Qiick\Standards\Erasure\Support\ErasureRecording;

foreach (glob(__DIR__.'/../Erasure/Support/*.php') as $supportFile) {
    require_once $supportFile;
}

foreach ([ErasureFixture::class, ErasurePerson::class, ErasureRecording::class] as $managedClass) {
    $expectedPath = realpath(__DIR__.'/../Erasure/Support/'.substr($managedClass, strrpos($managedClass, '\\') + 1).'.php');

    if ((new ReflectionClass($managedClass))->getFileName() !== $expectedPath) {
        it('loads the managed erasure support classes for the export suite', function () use ($managedClass): void {
            throw new LogicException("{$managedClass} is not loaded from tests/Erasure/Support; remove the package's autoload mapping of Qiick\\Standards\\Erasure.");
        })->group('export');

        return;
    }
}

$exportFixture = require __DIR__.'/../Erasure/fixture.php';

if (! $exportFixture instanceof ErasureFixture) {
    it('has an erasure fixture for the export suite', function (): void {
        throw new LogicException('Implement tests/Erasure/fixture.php so the export suite can seed every store.');
    })->group('export');

    return;
}

foreach (ExportConformanceRunner::CHECKS as $checkId => $description) {
    it("{$checkId}: {$description}", function () use ($exportFixture, $checkId): void {
        (new ExportConformanceRunner($exportFixture))->run($checkId);

        expect(true)->toBeTrue();
    })->group('export');
}
