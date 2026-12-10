<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Variants;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Query\JoinClause;

/**
 * The global scope of HasVariants models, applied when a query runs (so an
 * enclosing within() applies):
 *
 * - a model exists only at the contexts where it has its #[Required]
 *   attributes: queries find it only there, and route model binding
 *   returns 404 elsewhere;
 * - the models a query fetches load their variants together, at the
 *   first read of a dimensional attribute of any of them.
 *
 * withoutGlobalScope(VariantScope::class) finds every model, at every
 * context (still loading their variants).
 *
 * @internal
 */
/**
 * @implements Scope<Model>
 */
final class VariantScope implements Scope
{
    public function apply(Builder $builder, Model $model): void
    {
        $variants = app(VariantRegistry::class);
        $loader = app(VariantLoader::class);

        foreach ($variants->layout($model::class)->requiredTables() as $table) {
            $context = $loader->context($model::class, $table);

            if ($context === null) {
                continue;
            }

            [$key, $ids] = $context;

            if ($ids === null) {
                // Served, but nothing was ever materialized there.
                $builder->whereRaw('1 = 0');

                continue;
            }

            if (self::joinInner($builder, "{$table->name} as {$table->alias($key)}")) {
                // Sorting joined the table: as an inner join, it finds only
                // the models with a row there.
                continue;
            }

            $builder->whereIn($model->getQualifiedKeyName(), static function (QueryBuilder $query) use ($table, $ids): void {
                $query->select($table->ownerColumn)->from($table->name)->where($ids);
            });
        }
    }

    /**
     * Make the query's join of the table an inner join, on this copy of the
     * query only. False when the query doesn't join it.
     *
     * @param  Builder<*>  $builder
     */
    private static function joinInner(Builder $builder, string $table): bool
    {
        $query = $builder->getQuery();

        foreach ($query->joins ?? [] as $index => $join) {
            if ($join instanceof JoinClause && $join->table === $table) {
                $inner = clone $join;
                $inner->type = 'inner';
                $query->joins[$index] = $inner;

                return true;
            }
        }

        return false;
    }

    /**
     * Group the fetched models for loading. Registered on the query itself:
     * Eloquent runs the after-query callbacks of the query, not of the
     * copy its scopes are applied to.
     */
    /**
     * @param  Builder<*>  $builder
     */
    public function extend(Builder $builder): void
    {
        $model = $builder->getModel();

        $builder->afterQuery(static function (mixed $result) use ($model): mixed {
            if (! is_iterable($result)) {
                return $result;
            }

            $models = [];

            foreach ($result as $item) {
                if ($item instanceof $model && $item->exists) {
                    $models[] = $item;
                }
            }

            // Loaded on the first read of any of them, for all of them.
            VariantBatch::of($models);

            return $result;
        });
    }
}
