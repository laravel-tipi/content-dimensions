<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Variants;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\JoinClause;
use Tipi\ContentDimensions\Contracts\DimensionalModel;
use Tipi\ContentDimensions\Coordinate;
use Tipi\ContentDimensions\Exceptions\UnservedContextException;
use WeakMap;

/**
 * What HasDimensions asks of a HasVariants model's variants: where a read's
 * value comes from, and the SQL that compares, sorts and selects copied
 * columns. Kept out of the model, so a model with variants gets no public
 * methods of the package's own.
 *
 * @internal
 */
final class ModelVariants
{
    /**
     * Loaded variants per model: context key => attribute => the
     * coordinate key its value comes from (null: no value). Kept outside
     * the models, so serializing a model never carries them.
     *
     * @var WeakMap<Model, array<string, array<string, string|null>>>|null
     */
    private static ?WeakMap $loaded = null;

    public function __construct(
        private readonly VariantRegistry $variants,
        private readonly VariantLoader $loader,
        private readonly Materializer $materializer,
    ) {}

    /**
     * @param  array<string, string|null>  $sources  Attribute => coordinate key.
     */
    public static function remember(Model $model, string $context, array $sources): void
    {
        self::$loaded ??= new WeakMap;
        self::$loaded[$model] = [...(self::$loaded[$model] ?? []), $context => $sources];
    }

    /**
     * Forget the model's loaded variants and batch: its next read loads
     * them again, on its own.
     */
    public static function forget(Model $model): void
    {
        self::forgetLoaded($model);
        VariantBatch::forget($model);
    }

    private static function forgetLoaded(Model $model): void
    {
        if (self::$loaded !== null) {
            unset(self::$loaded[$model]);
        }
    }

    /**
     * Recompute the variants the written changes affect.
     *
     * @param  array<string, array<string, mixed>>  $changes  Coordinate key => attribute => value.
     */
    public function materialize(Model&DimensionalModel $model, array $changes): void
    {
        self::forgetLoaded($model);
        $this->materializer->materialize($model, $changes);
    }

    public function delete(Model $model): void
    {
        self::forgetLoaded($model);
        $this->materializer->forget($model);
    }

    /**
     * Where the attribute's value at the coordinate comes from: [true,
     * coordinate key or null] from the variant, loaded with the models
     * fetched together; or [false, null] when the value is resolved at read
     * time instead: for a model fetched alone, and at an unserved context
     * when reads resolve it.
     *
     * @return array{0: bool, 1: string|null}
     *
     * @throws UnservedContextException
     */
    public function source(Model $model, string $attribute, Coordinate $coordinate): array
    {
        if (isset(self::$loaded[$model][$coordinate->key()])) {
            return [true, self::$loaded[$model][$coordinate->key()][$attribute] ?? null];
        }

        $table = $this->variants->layout($model::class)->tableOf($attribute);

        $batch = VariantBatch::for($model);

        if ($batch === null || count($batch->models) === 1) {
            // One model: resolving its loaded values costs less than loading
            // its variant (only the context must be served).
            $this->loader->context($model::class, $table, $coordinate);

            return [false, null];
        }

        $batch->load($coordinate->key(), $coordinate->values());

        if (isset(self::$loaded[$model][$coordinate->key()])) {
            return [true, self::$loaded[$model][$coordinate->key()][$attribute] ?? null];
        }

        $found = $this->loader->loadOne($model, $table, $coordinate);

        return $found === null ? [false, null] : [true, $found[$attribute] ?? null];
    }

    /**
     * The variants table holding the attribute's copied column, and the ids
     * of the context (the given values, the current ones filling the rest;
     * null ids: nothing was materialized there yet). Null when the
     * attribute isn't copied, or the context isn't served and queries
     * resolve it.
     *
     * @param  array<string, string>|Coordinate  $at
     * @return array{0: VariantTable, 1: string, 2: array<string, int>|null}|null [table, context key, column => id]
     *
     * @throws UnservedContextException
     */
    public function queryTarget(Model $model, string $attribute, array|Coordinate $at): ?array
    {
        $table = $this->variants->layout($model::class)->tableOf($attribute);

        if (! $table->isCopied($attribute)) {
            return null;
        }

        $context = $this->loader->context($model::class, $table, $at);

        return $context === null ? null : [$table, $context[0], $context[1]];
    }

    /**
     * Compare the attribute's copied column: the model's key in the owners
     * of the variants that match, which the database computes once (also
     * in OR groups) and can drive from the attribute's index. The
     * condition uses "{column}" for the column.
     *
     * @param  Builder<*>  $query
     * @param  array{0: VariantTable, 1: string, 2: array<string, int>|null}  $target
     * @param  list<mixed>  $bindings
     * @return array{0: string, 1: list<mixed>}
     */
    public function conditionSql(Model $model, Builder $query, string $attribute, array $target, string $condition, array $bindings, bool $negate = false): array
    {
        [$table, $key, $ids] = $target;

        if ($ids === null) {
            // Served, but nothing was ever materialized there: no values.
            return [$negate ? '1 = 1' : '1 = 0', []];
        }

        $grammar = $query->getQuery()->getGrammar();
        $alias = $table->alias($key);
        $context = implode(' and ', array_map(static fn (string $column): string => $grammar->wrap("{$alias}.{$column}").' = ?', array_keys($ids)));

        return [
            $grammar->wrap($model->getQualifiedKeyName()).($negate ? ' not in' : ' in').' (select '.$grammar->wrap("{$alias}.{$table->ownerColumn}")
                .' from '.$grammar->wrapTable($table->name).' as '.$grammar->wrap($alias)
                ." where {$context} and ".str_replace('{column}', $grammar->wrap("{$alias}.{$attribute}"), $condition).')',
            [...array_values($ids), ...$bindings],
        ];
    }

    /**
     * Order by the attribute's copied column, left-joined once per variants
     * table and context. Missing values sort last. VariantScope turns the
     * join of a table with required attributes into an inner join (its rows
     * exist for every model the scoped query finds), so a required
     * attribute's index orders the query. Without the scope, models missing
     * at the context sort where the database puts NULLs.
     *
     * @param  Builder<*>  $query
     * @param  array{0: VariantTable, 1: string, 2: array<string, int>|null}  $target
     * @return array{0: string, 1: list<mixed>}|null Null when nothing is materialized at the context.
     */
    public function orderSql(Model $model, Builder $query, string $attribute, array $target, string $direction): ?array
    {
        [$table, $key, $ids] = $target;

        if ($ids === null) {
            return null;
        }

        $alias = $table->alias($key);
        $joined = false;

        foreach ($query->getQuery()->joins ?? [] as $join) {
            $joined = $joined || $join->table === "{$table->name} as {$alias}";
        }

        if (! $joined) {
            // The joined columns must not replace the model's own.
            if ($query->getQuery()->columns === null) {
                $query->select($query->qualifyColumn('*'));
            }

            $query->join("{$table->name} as {$alias}", static function (JoinClause $join) use ($alias, $table, $ids, $model): void {
                $join->on("{$alias}.{$table->ownerColumn}", '=', $model->getQualifiedKeyName());

                foreach ($ids as $column => $id) {
                    $join->where("{$alias}.{$column}", '=', $id);
                }
            }, type: 'left');
        }

        $column = $query->getQuery()->getGrammar()->wrap("{$alias}.{$attribute}");

        return match (true) {
            in_array($attribute, $table->required, true) => ["{$column} {$direction}", []],
            $query->getModel()->getConnection()->getDriverName() === 'pgsql' => ["{$column} {$direction} nulls last", []],
            default => ["case when {$column} is null then 1 else 0 end, {$column} {$direction}", []],
        };
    }

    /**
     * The attribute's copied value as a scalar subquery: what dimensional
     * belongsTo relations compare their key with.
     *
     * @param  Builder<*>  $query
     * @param  array{0: VariantTable, 1: string, 2: array<string, int>|null}  $target
     * @return array{0: string, 1: list<mixed>}
     */
    public function valueSql(Model $model, Builder $query, string $attribute, array $target): array
    {
        [$table, $key, $ids] = $target;

        if ($ids === null) {
            return ['null', []];
        }

        $grammar = $query->getQuery()->getGrammar();
        $alias = $table->alias($key);
        $context = implode(' and ', array_map(static fn (string $column): string => $grammar->wrap("{$alias}.{$column}").' = ?', array_keys($ids)));

        return [
            '(select '.$grammar->wrap("{$alias}.{$attribute}").' from '.$grammar->wrapTable($table->name).' as '.$grammar->wrap($alias)
                .' where '.$grammar->wrap("{$alias}.{$table->ownerColumn}").' = '.$grammar->wrap($model->getQualifiedKeyName())." and {$context})",
            array_values($ids),
        ];
    }
}
