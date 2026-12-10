<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Concerns;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Tipi\ContentDimensions\Exceptions\InvalidDimensionalModelException;
use Tipi\ContentDimensions\Support\RankedCandidates;

/**
 * Stores dimensional values in a dedicated table with one row per
 * coordinate: the model's foreign key, a "coordinate" column holding the
 * coordinate key ("locale:de|market:germany") and one column per
 * dimensional attribute. A row only fills the attributes whose dimensions
 * are exactly the coordinate's; the table needs a unique index on the
 * foreign key and the coordinate.
 *
 * - The rows are the dimensionalValues() relation. with('dimensionalValues')
 *   loads all of them; withDimensionalValues() only those that reads at the
 *   current coordinate need.
 * - Values are read through the row model, so its casts apply, and compare
 *   like the table's columns.
 * - A row without any value is deleted.
 * - Rows are deleted with the model (not on soft delete), in one
 *   transaction. A foreign key with cascade also covers deletes that
 *   bypass the model.
 * - The rows are hidden from toArray(); dimensional attributes are
 *   serialized instead.
 *
 * @mixin Model
 */
trait HasTableDimensions
{
    use HasDimensions;
    use LoadsDimensionalRows;

    /**
     * The loaded rows collection that $dimensionalRowsByCoordinate indexes.
     */
    private ?Collection $indexedDimensionalRows = null;

    /**
     * @var array<string, Model>
     */
    private array $dimensionalRowsByCoordinate = [];

    /**
     * A row model to cast raw values with (pluck, select), made once.
     */
    private ?Model $dimensionalCastingRow = null;

    /**
     * The value rows. By convention the row model is the model's class name
     * followed by "DimensionalValue" (Wine → WineDimensionalValue). Define
     * this relation on the model to use another one.
     *
     * Constrain it only through withDimensionalValues(): values are read
     * from it, so other partial lists read as missing values.
     *
     * @return HasMany<Model, $this>
     */
    public function dimensionalValues(): HasMany
    {
        $valueModel = static::class.'DimensionalValue';

        if (! class_exists($valueModel)) {
            throw InvalidDimensionalModelException::missingValueModel(static::class, $valueModel);
        }

        return $this->hasMany($valueModel);
    }

    protected function storedDimensionalValue(string $attribute, string $coordinate): mixed
    {
        return ($this->dimensionalRows($coordinate)[$coordinate] ?? null)?->getAttribute($attribute);
    }

    protected function storedDimensionalValues(): array
    {
        $values = [];
        $attributes = $this->getDimensionalAttributes();

        foreach ($this->dimensionalRows() as $coordinate => $row) {
            foreach ($attributes as $attribute) {
                $value = $row->getAttribute($attribute);

                if ($value !== null) {
                    $values[$coordinate][$attribute] = $value;
                }
            }
        }

        return $values;
    }

    protected function prepareDimensionalWrite(array $changes): void
    {
        // Rows need the model's key, so they are written after the model.
    }

    /**
     * Each coordinate is written with one atomic upsert of the changed
     * columns, so concurrent writers never lose each other's coordinates
     * or attributes, and a row inserted meanwhile is updated instead. A
     * row left without values is deleted only if it is still empty.
     */
    protected function writeDimensionalValues(array $changes): void
    {
        $relation = $this->dimensionalValues();
        $this->ensureDimensionalConnection($relation->getRelated());
        $this->lockDimensionalOwnerOrFail();
        $owner = $relation->make()->getAttributes();
        $uniqueBy = [...array_keys($owner), 'coordinate'];

        /** @var array<string, list<array<string, mixed>>> $upserts rows grouped by their columns */
        $upserts = [];
        /** @var array<string, list<string>> $cleared coordinates grouped by the attributes they clear */
        $cleared = [];

        // A stable order, so concurrent writers lock rows in the same order.
        ksort($changes, SORT_STRING);

        foreach ($changes as $coordinate => $values) {
            $coordinate = (string) $coordinate;
            $group = implode(',', array_keys($values));

            if (array_filter($values, static fn (mixed $value): bool => $value !== null) === []) {
                $cleared[$group][] = $coordinate;

                continue;
            }

            // Fill a row model, so the row model's casts and mutators
            // produce the stored values.
            $row = $relation->make()->forceFill([...$values, 'coordinate' => $coordinate]);

            $upserts[$group][] = $row->getAttributes();
        }

        foreach ($upserts as $rows) {
            $update = array_values(array_diff(array_keys($rows[0]), $uniqueBy));

            $relation->getRelated()->newQuery()->upsert($rows, $uniqueBy, $update);
        }

        if ($cleared !== []) {
            $column = $relation->getRelated()->qualifyColumn('coordinate');

            foreach ($cleared as $group => $coordinates) {
                $this->dimensionalValues()
                    ->whereIn($column, $coordinates)
                    ->update(array_fill_keys(explode(',', $group), null));
            }

            $this->dimensionalValues()
                ->whereIn($column, array_merge(...array_values($cleared)))
                ->where(function (Builder $query): void {
                    foreach ($this->getDimensionalAttributes() as $attribute) {
                        $query->whereNull($attribute);
                    }
                })
                ->delete();
        }

        if ($this->relationLoaded('dimensionalValues')) {
            $this->setRelation('dimensionalValues', $this->dimensionalValues()->get());
        }
    }

    /**
     * One correlated subquery on the value table, served by its unique
     * index on the foreign key and the coordinate. It ranks the model's rows
     * at the candidates instead of coalescing a subquery per candidate:
     * faster on every database, and comparisons keep the column's type
     * (SQLite gives COALESCE() none). See docs/query-performance.md.
     */
    protected function dimensionalValueSql(Builder $query, string $attribute, array $candidates): array
    {
        return $this->rawDimensionalValueSql($query, $attribute, $candidates);
    }

    protected function rawDimensionalValueSql(Builder $query, string $attribute, array $candidates): array
    {
        $relation = $this->dimensionalValues();
        $related = $relation->getRelated();
        $column = $related->qualifyColumn($attribute);

        $value = $related->newQuery()
            ->select($column)
            ->whereColumn($relation->getQualifiedForeignKeyName(), $relation->getQualifiedParentKeyName())
            ->toBase();

        if (count($candidates) > 1) {
            // A row without the value yields NULL, as no row does, but must
            // not hide a later candidate's value.
            $value->whereNotNull($column);
        }

        RankedCandidates::apply($value, $related->qualifyColumn('coordinate'), $candidates);

        $value->limit(1);

        return ['('.$value->toSql().')', $value->getBindings()];
    }

    /**
     * Values compare like the value table's columns.
     */
    protected function compareDimensionalSql(Builder $query, array $value, string $operator, string|int|float $operand): array
    {
        return ["{$value[0]} {$operator} ?", [...$value[1], $operand]];
    }

    protected function compareDimensionalInSql(Builder $query, array $value, array $operands, bool $not): array
    {
        $placeholders = implode(', ', array_fill(0, count($operands), '?'));

        return ["{$value[0]} ".($not ? 'not in' : 'in')." ({$placeholders})", [...$value[1], ...$operands]];
    }

    protected function orderDimensionalSql(Builder $query, array $value, string $direction): array
    {
        [$sql, $bindings] = $value;

        return ["case when {$sql} is null then 1 else 0 end, {$sql} {$direction}", [...$bindings, ...$bindings]];
    }

    /**
     * The row model's cast of the attribute: the type of its copied
     * variant column (HasVariants).
     *
     * @internal
     */
    public function dimensionalCastOf(string $attribute): ?string
    {
        $cast = $this->dimensionalValues()->getRelated()->getCasts()[$attribute] ?? null;

        return is_string($cast) ? $cast : null;
    }

    /**
     * Cast by the row model, like model reads.
     */
    protected function castDimensionalValue(string $attribute, mixed $raw): mixed
    {
        $row = $this->dimensionalCastingRow ??= $this->dimensionalValues()->getRelated()->newInstance();

        return $row->setRawAttributes([$attribute => $raw])->getAttribute($attribute);
    }

    /**
     * Rows of the loaded (or lazily loaded) relation, keyed by coordinate.
     *
     * @return array<string, Model>
     */
    private function dimensionalRows(?string $needed = null): array
    {
        $rows = $this->loadedDimensionalRows($needed);

        if ($rows !== $this->indexedDimensionalRows) {
            $this->dimensionalRowsByCoordinate = [];

            foreach ($rows as $row) {
                $this->dimensionalRowsByCoordinate[(string) $row->getAttribute('coordinate')] = $row;
            }

            $this->indexedDimensionalRows = $rows;
        }

        return $this->dimensionalRowsByCoordinate;
    }
}
