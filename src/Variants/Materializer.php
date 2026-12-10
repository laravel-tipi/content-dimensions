<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Variants;

use BackedEnum;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;
use LogicException;
use Stringable;
use Tipi\ContentDimensions\Concerns\LoadsDimensionalRows;
use Tipi\ContentDimensions\Contracts\DimensionalModel;
use Tipi\ContentDimensions\Coordinate;

/**
 * Writes a model's variants: for each served context of each variants
 * table, what a read there resolves, with fallback. After a write only the
 * contexts whose fallback reaches a changed coordinate are recomputed.
 *
 * A variant row exists when at least one of its attributes resolves and
 * every #[Required] one does; a missing row reads as no values, and keeps
 * the model out of queries at that context when its table has required
 * attributes.
 *
 * @internal
 */
final class Materializer
{
    /**
     * @var array<string, list<Coordinate>> Dimension set => served contexts.
     */
    private array $contexts = [];

    public function __construct(
        private readonly VariantRegistry $variants,
    ) {}

    /**
     * The table's served contexts: every combination of its dimensions'
     * served values.
     *
     * @return list<Coordinate>
     */
    public function contexts(VariantTable $table): array
    {
        if (isset($this->contexts[$table->set()])) {
            return $this->contexts[$table->set()];
        }

        $combinations = [[]];

        foreach ($table->dimensions as $dimension) {
            $next = [];

            foreach ($combinations as $combination) {
                foreach ($this->variants->config->served[$dimension] as $value) {
                    $next[] = [...$combination, $dimension => $value];
                }
            }

            $combinations = $next;
        }

        return $this->contexts[$table->set()] = array_map(Coordinate::of(...), $combinations);
    }

    /**
     * Recompute the model's variants that the changes can affect; null
     * changes recompute every context (rebuilds).
     *
     * @param  Model&DimensionalModel  $model
     * @param  array<string, array<string, mixed>>|null  $changes  Coordinate key => attribute => value.
     */
    public function materialize(Model $model, ?array $changes = null): void
    {
        $layout = $this->variants->layout($model::class);
        $this->variants->ids->ensureServed();
        $stored = null;

        foreach ($layout->tables as $table) {
            $contexts = $changes === null ? $this->contexts($table) : $this->affected($model, $table, $changes);

            if ($contexts !== []) {
                // What is stored, not what this copy holds: another process
                // may have changed other attributes since it was loaded. The
                // save holds the model's lock, so the read is current.
                $stored ??= $this->stored($model);
                $this->write($stored, $table, $contexts);
            }
        }
    }

    /**
     * The model's values as stored, read again within the save.
     *
     * @param  Model&DimensionalModel  $model
     * @return Model&DimensionalModel
     */
    private function stored(Model $model): Model
    {
        $query = $model->newQueryWithoutScopes()->whereKey($model->getKey());

        if (isset(class_uses_recursive($model)[LoadsDimensionalRows::class])) {
            $query->with('dimensionalValues');
        }

        $stored = $query->first();

        return $stored instanceof DimensionalModel ? $stored : $model;
    }

    /**
     * Replace every variant of the models (one class, all values loaded),
     * in one transaction: what rebuilds do.
     *
     * @param  list<Model&DimensionalModel>  $models
     */
    public function rebuild(array $models): void
    {
        if ($models === []) {
            return;
        }

        $first = $models[0];
        $this->variants->ids->ensureServed();

        $first->getConnection()->transaction(function () use ($models, $first): void {
            foreach ($this->variants->layout($first::class)->tables as $table) {
                $rows = [];

                foreach ($models as $model) {
                    foreach ($this->contexts($table) as $context) {
                        $row = $this->row($model, $table, $context);

                        if ($row !== null) {
                            $rows[] = $row;
                        }
                    }
                }

                $this->query($first, $table)->whereIn($table->ownerColumn, array_map(static fn (Model $model): mixed => $model->getKey(), $models))->delete();

                foreach (array_chunk($rows, 500) as $chunk) {
                    $this->query($first, $table)->insert($chunk);
                }
            }
        });
    }

    /**
     * Delete the rows of contexts that are no longer served.
     *
     * @param  class-string<Model>  $class
     * @return int The rows deleted.
     */
    public function pruneUnserved(string $class): int
    {
        $this->variants->ids->ensureServed();
        $model = new $class;
        $deleted = 0;

        foreach ($this->variants->layout($class)->tables as $table) {
            $query = $this->query($model, $table);

            $query->where(function (QueryBuilder $query) use ($table): void {
                foreach ($table->dimensions as $dimension) {
                    $served = array_map(fn (string $value): ?int => $this->variants->ids->id($dimension, $value), $this->variants->config->served[$dimension]);
                    $query->orWhereNotIn(VariantTable::contextColumn($dimension), array_values(array_filter($served, is_int(...))));
                }
            });

            $deleted += $query->delete();
        }

        return $deleted;
    }

    /**
     * Delete every variant of the model.
     */
    public function forget(Model $model): void
    {
        foreach ($this->variants->layout($model::class)->tables as $table) {
            $this->query($model, $table)->where($table->ownerColumn, $model->getKey())->delete();
        }
    }

    /**
     * The contexts whose reads of a changed attribute try a changed
     * coordinate.
     *
     * @param  Model&DimensionalModel  $model
     * @param  array<string, array<string, mixed>>  $changes
     * @return list<Coordinate>
     */
    private function affected(Model $model, VariantTable $table, array $changes): array
    {
        $changed = [];

        foreach ($changes as $coordinate => $values) {
            foreach (array_keys($values) as $attribute) {
                if ($table->has($attribute)) {
                    $changed[$attribute][$coordinate] = true;
                }
            }
        }

        if ($changed === []) {
            return [];
        }

        $dimensions = $model->getModelDimensions();
        $affected = [];

        foreach ($this->contexts($table) as $context) {
            foreach ($changed as $attribute => $coordinates) {
                foreach ($dimensions->candidates($attribute, $context) as $candidate) {
                    if (isset($coordinates[$candidate->key()])) {
                        $affected[] = $context;

                        continue 3;
                    }
                }
            }
        }

        return $affected;
    }

    /**
     * @param  Model&DimensionalModel  $model
     * @param  list<Coordinate>  $contexts
     */
    private function write(Model $model, VariantTable $table, array $contexts): void
    {
        $rows = [];
        $deleted = [];

        foreach ($contexts as $context) {
            $row = $this->row($model, $table, $context);

            if ($row !== null) {
                $rows[] = $row;
            } else {
                $deleted[] = [...$this->contextIds($table, $context), $table->ownerColumn => $model->getKey()];
            }
        }

        if ($rows !== []) {
            $this->query($model, $table)->upsert($rows, $table->primaryKey(), array_values(array_diff(array_keys($rows[0]), $table->primaryKey())));
        }

        foreach ($deleted as $key) {
            $this->query($model, $table)->where($key)->delete();
        }
    }

    /**
     * The variant row at a context, or null when there is none: no
     * attribute resolves, or a required one doesn't.
     *
     * @param  Model&DimensionalModel  $model
     * @return array<string, mixed>|null
     */
    private function row(Model $model, VariantTable $table, Coordinate $context): ?array
    {
        $row = $this->contextIds($table, $context);
        $row[$table->ownerColumn] = $model->getKey();
        $resolved = false;

        foreach ($table->attributes as $attribute) {
            $value = $model->resolveDimensionalValue($attribute, $context);
            $row[VariantTable::pointerColumn($attribute)] = $value->source?->key();

            if ($table->isCopied($attribute)) {
                $row[$attribute] = $this->columnValue($model, $table, $attribute, $value->value);
            }

            if ($value->source !== null) {
                $resolved = true;
            } elseif (in_array($attribute, $table->required, true)) {
                return null;
            }
        }

        return $resolved ? $row : null;
    }

    /**
     * @return array<string, int>
     */
    private function contextIds(VariantTable $table, Coordinate $context): array
    {
        $ids = [];

        foreach ($table->dimensions as $dimension) {
            $ids[VariantTable::contextColumn($dimension)] = $this->variants->ids->id($dimension, $context->get($dimension))
                ?? throw new LogicException("[{$dimension}: {$context->get($dimension)}] has no id; run php artisan content-dimensions:rebuild.");
        }

        return $ids;
    }

    /**
     * A value as its copied column stores it.
     */
    private function columnValue(Model $model, VariantTable $table, string $attribute, mixed $value): mixed
    {
        $column = $table->copied[$attribute];

        $value = match (true) {
            $value === null, is_int($value), is_float($value) => $value,
            is_bool($value) => $column->type === 'boolean' ? $value : (int) $value,
            $value instanceof BackedEnum => $value->value,
            $value instanceof DateTimeInterface => $value->format($column->type === 'date' ? 'Y-m-d' : 'Y-m-d H:i:s'),
            is_string($value), $value instanceof Stringable => (string) $value,
            default => throw new LogicException(sprintf('[%s] of [%s] is copied into its variants table, but holds %s: copy only scalar values.', $attribute, $model::class, get_debug_type($value))),
        };

        if (is_string($value) && $column->length !== null && mb_strlen($value) > $column->length) {
            throw new LogicException(sprintf('[%1$s] of [%2$s] is longer than its copied variant column (%3$d characters): give it a longer column in #[Indexed] or #[Copied] (for example \'%1$s\' => \'string:500\'), or leave it out of both.', $attribute, $model::class, $column->length));
        }

        return $value;
    }

    private function query(Model $model, VariantTable $table): QueryBuilder
    {
        return $model->getConnection()->table($table->name);
    }
}
