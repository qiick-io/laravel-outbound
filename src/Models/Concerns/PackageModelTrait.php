<?php

declare(strict_types=1);

namespace Qiick\Outbound\Models\Concerns;

use Carbon\CarbonInterface;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Support\Facades\Date;
use LogicException;
use Qiick\Outbound\Crypto\VersionedEncryptedCast;
use SensitiveParameterValue;

/**
 * Shared rules of the package's webhook models.
 *
 * - A UUID v7 `public_id` is filled on create and is the route key, while the
 *   bigint primary key stays auto-incrementing. Public ids are the only ids
 *   that leave the database (2026-11-20 fleet contracts: UUIDs on the wire),
 *   so `id`, foreign keys and sensitive columns are hidden from arrays.
 * - Mass assignment takes an explicit, minimal allow-list per model; every
 *   other attribute (ids, lifecycle state, secret bytes, the stored body) is
 *   written by the package itself or through a dedicated model method.
 * - A new instance starts with the table's column defaults, so it reads like
 *   a stored row before it is saved or refreshed.
 * - Encrypted columns are readable only together with the row's `public_id`
 *   and endpoint ({@see VersionedEncryptedCast}), so the id exists before the
 *   first of them is set, and they are encrypted again when either changes.
 * - Every date is stored and read as UTC, whatever `app.timezone` says
 *   (every package timestamp is UTC). The columns carry no time zone, so
 *   a local wall clock would move a grace period or a retry by an hour at
 *   each daylight-saving change.
 *
 * The rules are applied in Eloquent's `initialize{Trait}` hook instead of
 * property defaults, so each one is executed code the mutation suite checks.
 *
 * @internal
 */
trait PackageModelTrait
{
    use HasUuids;

    /**
     * The only attributes `fill()` and `create()` accept.
     *
     * @return list<string>
     */
    abstract protected function fillableAttributes(): array;

    /**
     * Foreign keys and sensitive columns hidden from arrays and JSON, on top of `id`.
     *
     * @return list<string>
     */
    abstract protected function privateAttributes(): array;

    /**
     * The table's column defaults, as stored values.
     *
     * @return array<string, bool|int|string>
     */
    abstract protected function databaseDefaults(): array;

    /** @return list<string> Attributes whose raw or cached values are sensitive. */
    protected function diagnosticSensitiveAttributes(): array
    {
        return [];
    }

    /**
     * Keep model state useful for diagnostics without exposing secret-bearing
     * attributes, including their original and changed values. Use PHP's
     * protected property keys so Symfony replaces the raw values as well.
     *
     * @return array<array-key, mixed>
     */
    public function __debugInfo()
    {
        $properties = get_mangled_object_vars($this);
        $sensitiveAttributes = array_flip($this->diagnosticSensitiveAttributes());

        foreach ($this->diagnosticAttributeStores() as $name => $attributes) {
            $properties["\0*\0".$name] = array_diff_key($attributes, $sensitiveAttributes);
        }

        return $properties;
    }

    /**
     * PHP snapshots of secret-bearing models are unsafe. Queue jobs can still
     * use Laravel's model identifiers, which are reloaded at execution time.
     *
     * @return list<string>
     */
    public function __sleep()
    {
        $sensitiveAttributes = $this->diagnosticSensitiveAttributes();

        foreach ($this->diagnosticAttributeStores() as $attributes) {
            foreach ($sensitiveAttributes as $attribute) {
                if (isset($attributes[$attribute])) {
                    throw new LogicException('A webhook model with sensitive attributes must be serialized by reference.');
                }
            }
        }

        /** @var list<string> $properties */
        $properties = parent::__sleep();

        return $properties;
    }

    /**
     * Eloquent can retain sensitive attributes in any of these stores.
     *
     * @return array<string, array<array-key, mixed>>
     */
    private function diagnosticAttributeStores(): array
    {
        return [
            'attributes' => $this->attributes,
            'original' => $this->original,
            'changes' => $this->changes,
            'previous' => $this->previous,
            'classCastCache' => $this->classCastCache,
            'attributeCastCache' => $this->attributeCastCache,
        ];
    }

    public function initializePackageModelTrait(): void
    {
        $this->fillable = $this->fillableAttributes();
        $this->guarded = ['*'];
        $this->hidden = ['id', ...$this->privateAttributes()];
        $this->attributes = [...$this->databaseDefaults(), ...$this->attributes];
    }

    /**
     * Only `public_id` is generated: listing `id` here would turn the primary
     * key into a non-incrementing string key.
     *
     * @return list<string>
     */
    public function uniqueIds(): array
    {
        return ['public_id'];
    }

    public function getRouteKeyName(): string
    {
        return 'public_id';
    }

    /**
     * Direct property assignments pass secrets into the model setter.
     *
     * @param  string  $key
     * @param  mixed  $value
     * @return void
     */
    public function __set($key, #[\SensitiveParameter] $value)
    {
        $this->setAttribute($key, $value);
    }

    /**
     * @param  string  $key
     * @param  mixed  $value
     */
    public function setAttribute($key, #[\SensitiveParameter] $value): mixed
    {
        if (! in_array($key, VersionedEncryptedCast::contextColumns($this->getTable()), true)) {
            if (in_array($key, $this->encryptedColumns(), true)) {
                if (! $this->exists) {
                    $this->setUniqueIds();
                }

                // Eloquent passes the value through unannotated frames before the cast runs.
                $value = new SensitiveParameterValue($value);
            }

            return parent::setAttribute($key, $value);
        }

        $decryptedValues = [];

        // Without a public id there is only the raw ciphertext of a replicated row, which replicate() handles.
        if (isset($this->attributes['public_id']) && ($this->attributes[$key] ?? null) !== $value) {
            foreach ($this->encryptedColumns() as $column) {
                if (isset($this->attributes[$column])) {
                    $decryptedValues[$column] = $this->getAttribute($column);
                }
            }
        }

        parent::setAttribute($key, $value);

        foreach ($decryptedValues as $column => $decryptedValue) {
            parent::setAttribute($column, new SensitiveParameterValue($decryptedValue));
        }

        return $this;
    }

    /**
     * The copy gets its own `public_id`, so the copied ciphertext would not be
     * readable there. A value a `replicating` listener set is kept.
     *
     * @param  array<int, string>|null  $except
     */
    public function replicate(?array $except = null): static
    {
        $copy = parent::replicate($except);

        foreach ($this->encryptedColumns() as $column) {
            if (isset($copy->attributes[$column]) && $copy->attributes[$column] === ($this->attributes[$column] ?? null)) {
                $copy->setAttribute($column, $this->getAttribute($column));
            }
        }

        return $copy;
    }

    /**
     * @return list<string>
     */
    private function encryptedColumns(): array
    {
        return array_keys(array_filter(
            $this->getCasts(),
            static fn (mixed $cast): bool => is_string($cast) && str_starts_with($cast, VersionedEncryptedCast::class),
        ));
    }

    /**
     * Eloquent reads a stored string, and parses an assigned one, in
     * `app.timezone`; a string without its own zone is UTC here instead. A
     * date that names its instant (an object, a unix time, a string with an
     * offset) is converted to UTC, so `fromDateTime()` stores UTC too.
     *
     * @param  mixed  $value
     */
    protected function asDateTime($value): CarbonInterface
    {
        if ($value instanceof DateTimeInterface) {
            return Date::instance($value)->utc();
        }

        if (is_string($value) && ! is_numeric($value)) {
            return Date::parse($value, 'UTC')->utc();
        }

        return parent::asDateTime($value)->utc();
    }
}
