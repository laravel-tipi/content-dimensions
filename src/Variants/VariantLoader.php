<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Variants;

use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use Tipi\ContentDimensions\Concerns\LoadsDimensionalRows;
use Tipi\ContentDimensions\Coordinate;
use Tipi\ContentDimensions\DimensionRegistry;
use Tipi\ContentDimensions\Exceptions\UnservedContextException;

/**
 * Loads the variants of fetched models at the current context: for each
 * variants table, the coordinate every attribute's value comes from (one
 * query per table), then the stored values at exactly those coordinates
 * (one query, for storages with value rows). Reads then need no fallback.
 *
 * @internal
 */
final readonly class VariantLoader
{
    public function __construct(
        private VariantRegistry $variants,
        private DimensionRegistry $dimensions,
    ) {}

    /**
     * The table's context at the given values (the current values filling
     * the rest): its key and the ids of its dimension values. Null when a
     * value isn't served and variants.unserved is "resolve".
     *
     * @param  class-string<Model>  $class
     * @param  array<string, string>|Coordinate  $at
     * @return array{0: string, 1: array<string, int>|null}|null [context key, column => id; null when not materialized yet]
     *
     * @throws UnservedContextException
     */
    public function context(string $class, VariantTable $table, array|Coordinate $at = []): ?array
    {
        $at = $this->dimensions->coordinate($at);
        $values = [];
        $ids = [];

        foreach ($table->dimensions as $dimension) {
            $value = $at->has($dimension) ? $at->get($dimension) : $this->dimensions->currentValue($dimension);

            if (! $this->variants->config->serves($dimension, $value)) {
                return $this->variants->config->unserved === 'throw'
                    ? throw new UnservedContextException($class, $dimension, $value)
                    : null;
            }

            $values[$dimension] = $value;
            $id = $this->variants->ids->id($dimension, $value);

            if ($ids !== null) {
                $ids = $id === null ? null : [...$ids, VariantTable::contextColumn($dimension) => $id];
            }
        }

        return [Coordinate::of($values)->key(), $ids];
    }

    /**
     * Load the variants of the models (of one HasVariants class) at the
     * context (the given values, the current ones filling the rest).
     *
     * @param  iterable<Model>  $models
     * @param  array<string, string>|Coordinate  $at
     */
    public function load(iterable $models, array|Coordinate $at = []): void
    {
        $byKey = [];

        foreach ($models as $model) {
            $byKey[(string) $model->getKey()] = $model;
        }

        if ($byKey === []) {
            return;
        }

        $first = reset($byKey);
        $class = $first::class;
        $coordinates = [];

        foreach ($this->variants->layout($class)->tables as $table) {
            try {
                $context = $this->context($class, $table, $at);
            } catch (UnservedContextException) {
                // Only a read of that table's attributes fails.
                continue;
            }

            if ($context === null) {
                continue;
            }

            [$key, $ids] = $context;
            $pointers = $ids === null ? [] : $this->pointers($first, $table, $ids, array_map(static fn (Model $model): mixed => $model->getKey(), array_values($byKey)));

            foreach ($byKey as $owner => $model) {
                $found = $pointers[$owner] ?? array_fill_keys($table->attributes, null);
                ModelVariants::remember($model, $key, $found);

                foreach ($found as $source) {
                    if ($source !== null) {
                        $coordinates[$source] = true;
                    }
                }
            }
        }

        if ($coordinates !== [] && isset(class_uses_recursive($class)[LoadsDimensionalRows::class])) {
            $class::loadDimensionalRowsAt(new EloquentCollection(array_values($byKey)), array_keys($coordinates));
        }
    }

    /**
     * One model's pointers at a context it wasn't loaded at, or null when
     * the context isn't served and variants.unserved is "resolve".
     *
     * @param  array<string, string>|Coordinate  $at
     * @return array<string, string|null>|null Attribute => source coordinate key.
     */
    public function loadOne(Model $model, VariantTable $table, array|Coordinate $at): ?array
    {
        $context = $this->context($model::class, $table, $at);

        if ($context === null) {
            return null;
        }

        [$key, $ids] = $context;
        $found = ($ids === null ? [] : $this->pointers($model, $table, $ids, [$model->getKey()]))[(string) $model->getKey()]
            ?? array_fill_keys($table->attributes, null);

        ModelVariants::remember($model, $key, $found);

        return $found;
    }

    /**
     * @param  array<string, int>  $ids
     * @param  list<mixed>  $owners
     * @return array<string, array<string, string|null>> Owner key (as a string) => attribute => source coordinate key.
     */
    private function pointers(Model $model, VariantTable $table, array $ids, array $owners): array
    {
        $columns = array_map(VariantTable::pointerColumn(...), $table->attributes);
        $found = [];

        $rows = $model->getConnection()->table($table->name)
            ->where($ids)
            ->whereIn($table->ownerColumn, $owners)
            ->get([$table->ownerColumn, ...$columns]);

        foreach ($rows as $row) {
            $row = (array) $row;
            $pointers = [];

            foreach ($table->attributes as $attribute) {
                $pointers[$attribute] = $row[VariantTable::pointerColumn($attribute)];
            }

            $found[(string) $row[$table->ownerColumn]] = $pointers;
        }

        return $found;
    }
}
