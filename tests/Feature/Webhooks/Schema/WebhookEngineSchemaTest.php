<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Engine-dependent schema checks that Laravel's portable Schema API cannot
 * express: MySQL-family collations and the absence of MySQL's 32-bit TIMESTAMP.
 * The suite runs per engine in CI, so each driver inspects its own catalogue.
 */

$packageTables = [
    'webhook_endpoints',
    'webhook_endpoint_secrets',
    'webhook_subscriptions',
    'webhook_deliveries',
    'webhook_delivery_attempts',
    'webhook_encryption_conversions',
    'webhook_worker_time',
];

$readCatalogueString = static function (mixed $catalogueRow, string $fieldName): string {
    if (! is_object($catalogueRow)) {
        throw new RuntimeException('Expected a catalogue row object.');
    }

    $fieldValue = get_object_vars($catalogueRow)[$fieldName] ?? null;

    if (! is_string($fieldValue)) {
        throw new RuntimeException("Expected {$fieldName} to be a string.");
    }

    return $fieldValue;
};

it('uses a no-pad binary collation for case-exact identifiers on MySQL and MariaDB', function () use ($readCatalogueString): void {
    $connection = Schema::getConnection();
    $driverName = $connection->getDriverName();

    // PostgreSQL and SQLite compare these strings case-sensitively without a
    // configurable collation; the unique-key tests cover their behaviour.
    if (! in_array($driverName, ['mysql', 'mariadb'], true)) {
        expect(in_array($driverName, ['pgsql', 'sqlite'], true))->toBeTrue()
            ->and(Schema::hasColumn('webhook_subscriptions', 'event_type'))->toBeTrue()
            ->and(Schema::hasColumn('webhook_deliveries', 'event_id'))->toBeTrue()
            ->and(Schema::hasColumn('webhook_deliveries', 'event_type'))->toBeTrue();

        return;
    }

    // Laravel strips the `-MariaDB` suffix from getServerVersion(), so the
    // driver name is the reliable signal; the version string still helps a
    // mysql connection pointed at a MariaDB server.
    $isMariaDatabase = $connection->getDriverName() === 'mariadb'
        || str_contains(strtolower((string) $connection->getServerVersion()), 'mariadb');
    $expectedCollation = $isMariaDatabase ? 'utf8mb4_nopad_bin' : 'utf8mb4_0900_bin';
    $caseExactColumns = [
        ['webhook_subscriptions', 'event_type'],
        ['webhook_deliveries', 'event_id'],
        ['webhook_deliveries', 'event_type'],
    ];

    foreach ($caseExactColumns as [$table, $column]) {
        $catalogueRow = DB::selectOne(
            'select COLLATION_NAME as collation_name from information_schema.COLUMNS where TABLE_SCHEMA = database() and TABLE_NAME = ? and COLUMN_NAME = ?',
            [$table, $column],
        );
        $collation = $readCatalogueString($catalogueRow, 'collation_name');

        expect(strtolower($collation))->toBe($expectedCollation);
    }
});

it('uses engine date-time storage instead of MySQL TIMESTAMP in every package table', function () use ($packageTables, $readCatalogueString): void {
    /*
     * SQLite maps both dateTime and timestamp to `datetime`, and PostgreSQL
     * maps both to `timestamp without time zone`; only MySQL's TIMESTAMP has
     * the 2038 limit and session-time-zone conversion. Each driver therefore
     * inspects the catalogue type it actually stores.
     */
    $driverName = Schema::getConnection()->getDriverName();
    $forbiddenColumns = [];

    if ($driverName === 'sqlite') {
        foreach ($packageTables as $table) {
            $declaredColumns = DB::select(sprintf('pragma table_info("%s")', $table));

            foreach ($declaredColumns as $declaredColumn) {
                $declaredType = strtolower($readCatalogueString($declaredColumn, 'type'));

                if (str_contains($declaredType, 'timestamp')) {
                    $forbiddenColumns[] = $table.'.'.$readCatalogueString($declaredColumn, 'name');
                }
            }
        }
    } else {
        $isMysqlFamily = in_array($driverName, ['mysql', 'mariadb'], true);
        $schemaCondition = $isMysqlFamily ? 'table_schema = database()' : 'table_schema = current_schema()';
        $placeholders = implode(', ', array_fill(0, count($packageTables), '?'));
        // Laravel's MySQL driver upper-cases unaliased catalogue columns; an
        // explicit alias keeps the row keys identical on every engine.
        $catalogueRows = DB::select(
            "select table_name as table_name, column_name as column_name, data_type as data_type from information_schema.columns where {$schemaCondition} and table_name in ({$placeholders})",
            $packageTables,
        );

        foreach ($catalogueRows as $catalogueRow) {
            $dataType = strtolower($readCatalogueString($catalogueRow, 'data_type'));
            $isForbidden = $isMysqlFamily
                ? $dataType === 'timestamp'
                : $dataType === 'timestamp with time zone';

            if ($isForbidden) {
                $forbiddenColumns[] = $readCatalogueString($catalogueRow, 'table_name').'.'.$readCatalogueString($catalogueRow, 'column_name');
            }
        }
    }

    expect($forbiddenColumns)->toBe([]);
});
