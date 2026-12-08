<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Tipi\ContentDimensions\Coordinate;
use Tipi\ContentDimensions\DimensionRegistry;
use Tipi\ContentDimensions\Tests\Fixtures\Dimensions\LocaleDimension;
use Tipi\ContentDimensions\Tests\Fixtures\Dimensions\MarketDimension;
use Tipi\ContentDimensions\Tests\Fixtures\Models\Wine;
use Tipi\ContentDimensions\Tests\TestCase;

pest()->extend(TestCase::class)->in('Feature');

function dimensions(): DimensionRegistry
{
    return app(DimensionRegistry::class);
}

function useMarket(string $market): void
{
    app(MarketDimension::class)->current = $market;
}

function useLocale(string $locale): void
{
    app(LocaleDimension::class)->current = $locale;
}

/**
 * @param  list<Coordinate>  $coordinates
 * @return list<string>
 */
function keys(array $coordinates): array
{
    return array_map(static fn (Coordinate $coordinate): string => $coordinate->key(), $coordinates);
}

/**
 * Create and save a wine with values by coordinate key.
 *
 * @template T of Wine
 *
 * @param  class-string<T>  $class
 * @param  array<string, array<string, mixed>>  $values
 * @param  array<string, mixed>  $attributes
 * @return T
 */
function wine(array $values = [], array $attributes = [], string $class = Wine::class): Wine
{
    $wine = new $class($attributes);
    $wine->fillDimensionalValues($values)->save();

    return $wine;
}

/**
 * A fresh copy, with nothing loaded.
 *
 * @template T of Model
 *
 * @param  T  $model
 * @return T
 */
function reload(Model $model): Model
{
    return $model->newQuery()->findOrFail($model->getKey());
}

/**
 * The number of queries the callback runs.
 */
function countQueries(Closure $callback): int
{
    DB::flushQueryLog();
    DB::enableQueryLog();

    try {
        $callback();
    } finally {
        DB::disableQueryLog();
    }

    return count(DB::getQueryLog());
}

/**
 * The stored rows of a value table: coordinate => non-null columns.
 *
 * @return array<string, array<string, mixed>>
 */
function rows(string $table = 'wine_dimensional_values'): array
{
    $rows = [];

    foreach (DB::table($table)->orderBy('coordinate')->get() as $row) {
        $values = array_filter(
            array_diff_key((array) $row, array_flip(['id', 'wine_id', 'soft_wine_id', 'untimed_wine_id', 'coordinate', 'created_at', 'updated_at'])),
            static fn (mixed $value): bool => $value !== null,
        );
        $rows[$row->coordinate] = $values;
    }

    return $rows;
}
