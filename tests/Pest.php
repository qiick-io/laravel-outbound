<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Qiick\Outbound\Tests\Support\PackageTestCase;

require __DIR__.'/mutant-process.php';

require __DIR__.'/Support/SsrfHelpers.php';

pest()->extend(PackageTestCase::class)->in('Feature', 'Unit', 'Arch', 'Erasure', 'Export');

/**
 * Put the test database back where an upgrade from 1.0.0-rc.5 starts: a fresh
 * one records at once that it has nothing to convert.
 */
function reopenLegacyConversion(): void
{
    DB::table('webhook_encryption_conversions')->delete();
}
