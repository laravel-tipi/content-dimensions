<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Concerns;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasOneOrMany;
use Illuminate\Support\Collection as BaseCollection;

/**
 * What the storages with value rows (table and shared) have in common: the
 * rows are the dimensionalValues() relation, with a coordinate column.
 *
 * - with('dimensionalValues') loads every row; withDimensionalValues() only
 *   the rows that reads at the given coordinates need. A model asked for
 *   anything else loads all of its rows, lazily: with
 *   Model::preventLazyLoading() Laravel reports it as usual.
 * - The rows are hidden from toArray(); dimensional attributes are
 *   serialized instead.
 *
 * @mixin Model
 *
 * @internal
 */
trait LoadsDimensionalRows
{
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
     * The value of the attribute's raw column or JSON in the value rows,
     * before casting: what pluck and select read.
     *
     * @param  non-empty-list<string>  $candidates
     * @return array{0: string, 1: list<mixed>}
     */
    abstract protected function rawDimensionalValueSql(Builder $query, string $attribute, array $candidates): array;

    /**
     * A raw value from rawDimensionalValueSql(), typed like model reads.
     */
    abstract protected function castDimensionalValue(string $attribute, mixed $raw): mixed;

    /**
     * The rows are storage: serialize the dimensional attributes instead.
     * makeVisible('dimensionalValues') to include them.
     */
    public function initializeLoadsDimensionalRows(): void
    {
        $this->makeHidden('dimensionalValues');
    }

    protected function dimensionalRowRelations(): array
    {
        return ['dimensionalValues'];
    }

    protected function dimensionalValueIsLoaded(string $attribute): bool
    {
        return true;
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
            ->with(['dimensionalValues' => function (HasOneOrMany $relation) use (&$coordinates, $at): void {
                // Computed when the query runs, so an enclosing within() applies.
                $keys = [];

                foreach ($at as $values) {
                    $keys += array_fill_keys($this->getModelDimensions()->candidateKeys($values), true);
                }

                $coordinates = array_keys($keys);

                $relation->whereIn($relation->getRelated()->qualifyColumn('coordinate'), $coordinates);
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

    /**
     * Values are typed like model reads.
     */
    protected function pluckDimensionalValues(Builder $query, string $attribute, array $candidates, string $key): BaseCollection
    {
        [$value, $bindings] = $this->rawDimensionalValueSql($query, $attribute, $candidates);
        $grammar = $query->getQuery()->getGrammar();

        return $query->toBase()
            ->select($key.' as tipi_dimensional_key')
            ->selectRaw("{$value} as ".$grammar->wrap('tipi_dimensional_value'), $bindings)
            ->pluck('tipi_dimensional_value', 'tipi_dimensional_key')
            ->map(fn (mixed $raw): mixed => $raw === null ? null : $this->castDimensionalValue($attribute, $raw));
    }

    protected function selectDimensionalValue(Builder $query, string $attribute, array $candidates, string $as): void
    {
        [$value, $bindings] = $this->rawDimensionalValueSql($query, $attribute, $candidates);

        $query->selectRaw("{$value} as ".$query->getQuery()->getGrammar()->wrap($as), $bindings);

        self::castSelectedDimensionalValue($query, $as, fn (mixed $raw): mixed => $raw === null ? null : $this->castDimensionalValue($attribute, $raw));
    }

    /**
     * Load the rows at exactly these coordinates for the models that have
     * none loaded yet, partially like withDimensionalValues(): what their
     * variants point to (HasVariants).
     *
     * @param  Collection<int, static>  $models
     * @param  list<string>  $coordinates
     *
     * @internal
     */
    public static function loadDimensionalRowsAt(Collection $models, array $coordinates): void
    {
        $models = $models->filter(static fn (Model $model): bool => ! $model->relationLoaded('dimensionalValues'));

        if ($models->isEmpty() || $coordinates === []) {
            return;
        }

        $models->load(['dimensionalValues' => static function (HasOneOrMany $relation) use ($coordinates): void {
            $relation->whereIn($relation->getRelated()->qualifyColumn('coordinate'), $coordinates);
        }]);

        foreach ($models as $model) {
            $model->rememberPartialDimensionalValues($coordinates);
        }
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
     * The loaded (or lazily loaded) rows. When only some coordinates were
     * eager loaded and $needed is not one of them (or every row is needed),
     * every row is loaded, lazily.
     */
    private function loadedDimensionalRows(?string $needed = null): Collection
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

        return $this->getRelationValue('dimensionalValues');
    }

    private function forgetPartialDimensionalValues(): void
    {
        $this->partialDimensionalRows = null;
        $this->partialDimensionalCoordinates = [];
    }
}
