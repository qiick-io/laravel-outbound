<?php

declare(strict_types=1);

namespace Qiick\Outbound\Tests\Export;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use InvalidArgumentException;
use JsonException;
use LogicException;
use Qiick\Outbound\Erasure\OrganisationScopeUnsupportedException;
use Qiick\Outbound\Export\OutboundExporter;
use Qiick\Standards\Erasure\Support\ErasureFixture;
use Qiick\Standards\Erasure\Support\ErasurePerson;
use ReflectionClass;
use ReflectionNamedType;

/**
 * The F37 export conformance checks X1–X7 for this package.
 *
 * Each check builds its own person through the erasure fixture, so the export
 * is proved against the same stores and rows the eraser scrubs. Messages carry
 * check ids, table names and counts; seeded personal values never appear in a
 * failure message.
 */
final class ExportConformanceRunner
{
    /** @var array<string, string> check id => what it proves */
    public const array CHECKS = [
        'X1' => 'the exporter, its signature and its container binding have the standard shape',
        'X2' => 'the container-returned export has the three stores, a valid basis and list rows',
        'X3' => 'the export covers every store the erasure fixture seeds',
        'X4' => 'the export contains no secrets and no internal user ids',
        'X5' => 'the export writes nothing and dispatches no event',
        'X6' => 'a person with no data gets empty rows in every store',
        'X7' => 'invalid input and an organisation scope throw without echoing their values',
    ];

    /** @var list<string> */
    private const array STORE_NAMES = [
        'webhook_endpoints',
        'webhook_deliveries',
        'webhook_delivery_attempts',
    ];

    /** @var list<string> */
    private const array FORBIDDEN_KEYS = [
        'id',
        'created_by',
        'endpoint_id',
        'delivery_id',
        'triggered_by',
        'next_attempt_triggered_by',
        'claimed_triggered_by',
        'public_key',
        'key_ref',
        'headers',
        'response_headers',
        'password',
    ];

    /** @var array<string, int> */
    private const array MINIMUM_SEEDED_ROWS = [
        'webhook_endpoints' => 1,
        'webhook_deliveries' => 2,
        'webhook_delivery_attempts' => 2,
    ];

    public function __construct(private readonly ErasureFixture $fixture) {}

    public function run(string $checkId): void
    {
        match ($checkId) {
            'X1' => $this->checkShape(),
            'X2' => $this->checkEmptyShape(),
            'X3' => $this->checkSameStoresAsEraser(),
            'X4' => $this->checkNoSecretsOrUserIds(),
            'X5' => $this->checkReadOnly(),
            'X6' => $this->checkEmptySubject(),
            'X7' => $this->checkInvalidInput(),
            default => throw new InvalidArgumentException("Unknown export check {$checkId}."),
        };
    }

    private function checkShape(): void
    {
        $exporter = new ReflectionClass(OutboundExporter::class);

        if (! $exporter->isFinal() || $exporter->getNamespaceName() !== 'Qiick\Outbound\Export' || $exporter->getShortName() !== 'OutboundExporter') {
            $this->fail('X1', 'the exporter must be a final Qiick\Outbound\Export\OutboundExporter');
        }

        $docblock = $exporter->getDocComment();

        if ($docblock === false || ! str_contains($docblock, "@api GDPR Art. 15 / 20 export of one person's data held by this package.")) {
            $this->fail('X1', 'the exporter must declare the F37 @api contract');
        }

        $method = $exporter->getMethod('export');

        if (! $method->isPublic() || (string) $method->getReturnType() !== 'array') {
            $this->fail('X1', 'export() must be public and return array');
        }

        $expectedParameters = [
            ['userId', 'string', false, null],
            ['userPublicId', 'string', false, null],
            ['publicIds', 'array', false, []],
            ['organisationId', 'string', true, null],
        ];
        $parameters = $method->getParameters();

        if (count($parameters) !== count($expectedParameters)) {
            $this->fail('X1', 'export() must take exactly four parameters');
        }

        foreach ($expectedParameters as $index => [$name, $typeName, $allowsNull, $default]) {
            $parameter = $parameters[$index];
            $type = $parameter->getType();

            if ($parameter->getName() !== $name || ! $type instanceof ReflectionNamedType || $type->getName() !== $typeName || $type->allowsNull() !== $allowsNull) {
                $this->fail('X1', 'export() parameter '.($index + 1).' has the wrong name or type');
            }

            if ($index < 2 && $parameter->isDefaultValueAvailable()) {
                $this->fail('X1', "export() parameter {$name} must be required");
            }

            if ($index >= 2 && (! $parameter->isDefaultValueAvailable() || $parameter->getDefaultValue() !== $default)) {
                $this->fail('X1', "export() parameter {$name} has the wrong default");
            }
        }

        if (! app()->make(OutboundExporter::class) instanceof OutboundExporter) {
            $this->fail('X1', 'the exporter must resolve from the container without arguments');
        }
    }

    private function checkEmptyShape(): void
    {
        $result = app(OutboundExporter::class)->export('999', '27b11982-b527-4c4d-8e35-7f8f4acbff1b');

        if (array_keys($result) !== self::STORE_NAMES) {
            $this->fail('X2', 'the export must name exactly the three erasure stores');
        }

        foreach ($result as $storeName => $store) {
            if (! is_array($store) || array_keys($store) !== ['basis', 'rows']) {
                $this->fail('X2', "store {$storeName} must hold only basis and rows");
            }

            if ($store['basis'] !== 'observed') {
                $this->fail('X2', "store {$storeName} must stay observed: that is the conservative floor for every store");
            }

            if (! is_array($store['rows']) || ! array_is_list($store['rows'])) {
                $this->fail('X2', "store {$storeName} rows must be a list");
            }
        }

        $this->encode('X2', $result);
    }

    private function checkSameStoresAsEraser(): void
    {
        $person = $this->fixture->makePerson();
        $this->fixture->seed($person, null);
        $result = $this->export($person);
        $this->assertRowBases('X3', $result);

        foreach (self::MINIMUM_SEEDED_ROWS as $storeName => $minimum) {
            if (count($result[$storeName]['rows']) < $minimum) {
                $this->fail('X3', "store {$storeName} exported fewer rows than the erasure fixture seeded");
            }
        }

        $encoded = $this->encode('X3', $result);
        $expectedValues = [
            $person->userPublicId,
            $person->publicIds[0],
            ...$person->identifiers,
            ...$person->otherPersonalValues,
        ];

        foreach ($expectedValues as $value) {
            if (! str_contains($encoded, $value)) {
                $this->fail('X3', 'a value the erasure fixture seeded is missing from the export');
            }
        }
    }

    private function checkNoSecretsOrUserIds(): void
    {
        $person = $this->fixture->makePerson();
        $this->fixture->seed($person, null);
        $result = $this->export($person);

        foreach ($result as $storeName => $store) {
            foreach ($store['rows'] as $row) {
                foreach (array_keys($row) as $key) {
                    if (in_array($key, self::FORBIDDEN_KEYS, true)) {
                        $this->fail('X4', "store {$storeName} exported the forbidden column {$key}");
                    }
                }

                $this->assertSecretPlaceholders('X4', $storeName, $row);
                $this->assertNoUserId('X4', $row, $person);
            }
        }

        $this->encode('X4', $result);
    }

    /**
     * A mixed store keeps the observed floor and every row declares the
     * basis that overrides it. The endpoint store must show both sides of
     * the mix: an observed endpoint row and a person-provided secret marker.
     *
     * @param  array<string, array{basis: string, rows: list<array<string, mixed>>}>  $result
     */
    private function assertRowBases(string $checkId, array $result): void
    {
        foreach ($result as $storeName => $store) {
            $bases = [];

            foreach ($store['rows'] as $row) {
                $basis = $row['basis'] ?? null;
                $bases[is_string($basis) ? $basis : '<invalid>'] = true;
            }

            if (! isset($bases['provided'])) {
                continue;
            }

            if ($store['basis'] !== 'observed') {
                $this->fail($checkId, "mixed store {$storeName} must keep the observed basis");
            }

            foreach ($store['rows'] as $row) {
                $basis = $row['basis'] ?? null;

                if (! is_string($basis) || ! in_array($basis, ['provided', 'observed'], true)) {
                    $this->fail($checkId, "every row of mixed store {$storeName} needs a scalar basis");
                }
            }

            if ($storeName === 'webhook_endpoints' && (! isset($bases['observed']) || count($bases) !== 2)) {
                $this->fail($checkId, 'the endpoint store must show observed and provided rows');
            }
        }
    }

    /**
     * A secret is present as a marker only: `secret: true` with a null value.
     *
     * @param  array<string, mixed>  $row
     */
    private function assertSecretPlaceholders(string $checkId, string $storeName, array $row): void
    {
        if (! array_key_exists('secret', $row)) {
            return;
        }

        if ($row['secret'] !== true || ! array_key_exists('value', $row) || $row['value'] !== null || ! isset($row['field']) || ! is_string($row['field'])) {
            $this->fail($checkId, "store {$storeName} exported a secret value or an invalid placeholder");
        }
    }

    private function checkReadOnly(): void
    {
        $person = $this->fixture->makePerson();
        $this->fixture->seed($person, null);
        $before = $this->snapshot();

        Event::fake();

        $this->export($person);

        Event::assertNothingDispatched();

        if ($this->snapshot() !== $before) {
            $this->fail('X5', 'the export changed a stored row');
        }
    }

    private function checkEmptySubject(): void
    {
        $person = $this->fixture->makePerson();
        $result = $this->export($person);

        foreach (self::STORE_NAMES as $storeName) {
            if ($result[$storeName]['rows'] !== []) {
                $this->fail('X6', "store {$storeName} has a row for a person with no data");
            }
        }
    }

    private function checkInvalidInput(): void
    {
        $person = $this->fixture->makePerson();
        $invalidPublicId = 'not-a-uuid-'.Str::lower(Str::random(12));

        try {
            $this->exportWith($person, $invalidPublicId);
            $this->fail('X7', 'an invalid public id did not throw InvalidArgumentException');
        } catch (InvalidArgumentException $exception) {
            if ($exception->getMessage() !== 'Outbound export public ids must be UUIDs.' || str_contains($exception->getMessage(), $invalidPublicId)) {
                $this->fail('X7', 'an invalid public id was echoed or produced the wrong error');
            }
        }

        $organisationId = 'organisation-'.Str::lower(Str::random(12));

        try {
            app(OutboundExporter::class)->export($person->userId, $person->userPublicId, [], $organisationId);
            $this->fail('X7', 'an organisation scope did not throw OrganisationScopeUnsupportedException');
        } catch (OrganisationScopeUnsupportedException $exception) {
            if (str_contains($exception->getMessage(), $organisationId)) {
                $this->fail('X7', 'an organisation scope was echoed in the error');
            }
        }
    }

    /**
     * @return array{webhook_endpoints: array{basis: string, rows: list<array<string, mixed>>}, webhook_deliveries: array{basis: string, rows: list<array<string, mixed>>}, webhook_delivery_attempts: array{basis: string, rows: list<array<string, mixed>>}}
     */
    private function export(ErasurePerson $person): array
    {
        return $this->exportWith($person, $person->userPublicId);
    }

    /**
     * @return array<string, array{basis: string, rows: list<array<string, mixed>>}>
     */
    private function exportWith(ErasurePerson $person, string $userPublicId): array
    {
        /** @var array<string, array{basis: string, rows: list<array<string, mixed>>}> $result */
        $result = app(OutboundExporter::class)->export($person->userId, $userPublicId, $person->publicIds);

        return $result;
    }

    /**
     * @param  array<string, mixed>  $value
     */
    private function assertNoUserId(string $checkId, array $value, ErasurePerson $person): void
    {
        foreach ($value as $item) {
            if (is_array($item)) {
                $this->assertNoUserId($checkId, $item, $person);

                continue;
            }

            if (is_scalar($item) && (string) $item === $person->userId) {
                $this->fail($checkId, 'an internal user id reached the export');
            }
        }
    }

    private function encode(string $checkId, mixed $value): string
    {
        try {
            return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        } catch (JsonException) {
            $this->fail($checkId, 'the export is not JSON encodable');
        }
    }

    /**
     * @return array<string, list<array<string, mixed>>>
     */
    private function snapshot(): array
    {
        $snapshot = [];

        foreach (['users', ...self::STORE_NAMES, 'webhook_endpoint_secrets', 'webhook_subscriptions'] as $table) {
            /** @var list<array<string, mixed>> $rows */
            $rows = DB::table($table)->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all();
            $snapshot[$table] = $rows;
        }

        return $snapshot;
    }

    private function fail(string $checkId, string $reason): never
    {
        throw new LogicException("{$checkId}: {$reason}");
    }
}
