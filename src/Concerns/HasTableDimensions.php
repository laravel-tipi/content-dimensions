<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Concerns;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Tipi\ContentDimensions\Exceptions\InvalidDimensionalModelException;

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
 * - Values are read through the row model, so its casts apply.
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

    public const string DIMENSIONAL_COORDINATE_COLUMN = 'coordinate';

    /**
     * The loaded rows collection that $dimensionalRowsByCoordinate indexes.
     */
    private ?Collection $indexedDimensionalRows = null;

    /**
     * @var array<string, Model>
     */
    private array $dimensionalRowsByCoordinate = [];

    /**
     * The rows collection withDimensionalValues() loaded partially, and
     * the coordinate keys it covers. Replacing the relation (a full load,
     * a write) makes it complete again.
     */
    private ?Collection $partialDimensionalRows = null;

    /**
     * @var array<string, true>
     */
    private array $partialDimensionalCoordinates = [];

    /**
     * The rows are storage: serialize the dimensional attributes instead.
     * makeVisible('dimensionalValues') to include them.
     */
    public function initializeHasTableDimensions(): void
    {
        $this->makeHidden('dimensionalValues');
    }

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
        $uniqueBy = [...array_keys($owner), self::DIMENSIONAL_COORDINATE_COLUMN];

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
            $row = $relation->make()->forceFill([...$values, self::DIMENSIONAL_COORDINATE_COLUMN => $coordinate]);

            $upserts[$group][] = $row->getAttributes();
        }

        foreach ($upserts as $rows) {
            $update = array_values(array_diff(array_keys($rows[0]), $uniqueBy));

            $relation->getRelated()->newQuery()->upsert($rows, $uniqueBy, $update);
        }

        if ($cleared !== []) {
            $column = $relation->getRelated()->qualifyColumn(self::DIMENSIONAL_COORDINATE_COLUMN);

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

    protected function reloadDimensionalValuesForUpdate(): void
    {
        $this->setRelation('dimensionalValues', $this->dimensionalValues()->lockForUpdate()->get());
    }

    protected function eagerLoadDimensionalValues(Builder $query, array $at): void
    {
        /** @var list<string>|null $coordinates set when the relation is loaded */
        $coordinates = null;

        $query
            ->with(['dimensionalValues' => function (HasMany $relation) use (&$coordinates, $at): void {
                // Computed when the query runs, so an enclosing within() applies.
                $keys = [];

                foreach ($at as $values) {
                    $keys += array_fill_keys($this->getModelDimensions()->candidateKeys($values), true);
                }

                $coordinates = array_keys($keys);

                $relation->whereIn($relation->getRelated()->qualifyColumn(self::DIMENSIONAL_COORDINATE_COLUMN), $coordinates);
            }])
            ->afterQuery(static function (mixed $result) use (&$coordinates): void {
                if ($coordinates === null || ! is_iterable($result)) {
                    return;
                }

                foreach ($result as $model) {
                    if ($model instanceof self) {
                        $model->rememberPartialDimensionalValues($coordinates);
                    }
                }
            });
    }

    protected function dimensionalRowRelations(): array
    {
        return ['dimensionalValues'];
    }

    /**
     * @param  list<string>  $coordinates
     */
    private function rememberPartialDimensionalValues(array $coordinates): void
    {
        if ($this->relationLoaded('dimensionalValues')) {
            $this->partialDimensionalRows = $this->getRelation('dimensionalValues');
            $this->partialDimensionalCoordinates = array_fill_keys($coordinates, true);
        }
    }

    /**
     * Rows of the loaded (or lazily loaded) relation, keyed by coordinate.
     * When only some coordinates were eager loaded and $needed is not one
     * of them (or every row is needed), every row is loaded, lazily: with
     * Model::preventLazyLoading() Laravel reports it as usual.
     *
     * @return array<string, Model>
     */
    private function dimensionalRows(?string $needed = null): array
    {
        if ($this->partialDimensionalRows !== null) {
            $loaded = $this->relationLoaded('dimensionalValues') ? $this->getRelation('dimensionalValues') : null;

            if ($loaded !== $this->partialDimensionalRows) {
                // Replaced since: complete.
                $this->forgetPartialDimensionalValues();
            } elseif ($needed === null || ! isset($this->partialDimensionalCoordinates[$needed])) {
                $this->forgetPartialDimensionalValues();
                $this->unsetRelation('dimensionalValues');
            }
        }

        $rows = $this->getRelationValue('dimensionalValues');

        if ($rows !== $this->indexedDimensionalRows) {
            $this->dimensionalRowsByCoordinate = [];

            foreach ($rows as $row) {
                $this->dimensionalRowsByCoordinate[(string) $row->getAttribute(self::DIMENSIONAL_COORDINATE_COLUMN)] = $row;
            }

            $this->indexedDimensionalRows = $rows;
        }

        return $this->dimensionalRowsByCoordinate;
    }

    private function forgetPartialDimensionalValues(): void
    {
        $this->partialDimensionalRows = null;
        $this->partialDimensionalCoordinates = [];
    }
}
