<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Tipi\ContentDimensions\Contracts\DimensionalModel;
use Tipi\ContentDimensions\Coordinate;
use Tipi\ContentDimensions\DimensionRegistry;
use Tipi\ContentDimensions\Tests\Fixtures\Dimensions\LocaleDimension;
use Tipi\ContentDimensions\Tests\Fixtures\Dimensions\MarketDimension;
use Tipi\ContentDimensions\Tests\Fixtures\Models\BaseWine;
use Tipi\ContentDimensions\Tests\Fixtures\Models\JsonWine;
use Tipi\ContentDimensions\Tests\Fixtures\Models\SharedWine;
use Tipi\ContentDimensions\Tests\Fixtures\Models\SoftJsonWine;
use Tipi\ContentDimensions\Tests\Fixtures\Models\SoftSharedWine;
use Tipi\ContentDimensions\Tests\Fixtures\Models\SoftWine;
use Tipi\ContentDimensions\Tests\Fixtures\Models\UntimedJsonWine;
use Tipi\ContentDimensions\Tests\Fixtures\Models\UntimedSharedWine;
use Tipi\ContentDimensions\Tests\Fixtures\Models\UntimedWine;
use Tipi\ContentDimensions\Tests\Fixtures\Models\VariantJsonWine;
use Tipi\ContentDimensions\Tests\Fixtures\Models\VariantSharedWine;
use Tipi\ContentDimensions\Tests\Fixtures\Models\VariantSoftJsonWine;
use Tipi\ContentDimensions\Tests\Fixtures\Models\VariantUlidSharedWine;
use Tipi\ContentDimensions\Tests\Fixtures\Models\VariantWine;
use Tipi\ContentDimensions\Tests\Fixtures\Models\Wine;
use Tipi\ContentDimensions\Tests\TestCase;
use Tipi\ContentDimensions\Variants\DimensionIds;
use Tipi\ContentDimensions\Variants\VariantRegistry;

pest()->extend(TestCase::class)->in('Feature', 'Benchmarks');

/*
 | Every behavior that does not depend on the storage runs against all three.
 */
dataset('storages', [
    'table' => Wine::class,
    'json' => JsonWine::class,
    'shared' => SharedWine::class,
]);

/*
 | The storages with value rows: eager loading.
 */
dataset('row storages', [
    'table' => Wine::class,
    'shared' => SharedWine::class,
]);

/*
 | Model lifecycle behavior must not depend on timestamps or soft deletes
 | either.
 */
dataset('models', [
    'table' => Wine::class,
    'table without timestamps' => UntimedWine::class,
    'table with soft deletes' => SoftWine::class,
    'json' => JsonWine::class,
    'json without timestamps' => UntimedJsonWine::class,
    'json with soft deletes' => SoftJsonWine::class,
    'shared' => SharedWine::class,
    'shared without timestamps' => UntimedSharedWine::class,
    'shared with soft deletes' => SoftSharedWine::class,
]);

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
 * @template T of BaseWine
 *
 * @param  array<string, array<string, mixed>>  $values
 * @param  array<string, mixed>  $attributes
 * @param  class-string<T>  $class
 * @return T
 */
function wine(array $values = [], array $attributes = [], string $class = Wine::class): BaseWine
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
 * What is stored for the model, read from a fresh copy: coordinate key =>
 * attribute => value.
 *
 * @return array<string, array<string, mixed>>
 */
function stored(Model $wine): array
{
    /** @var Model&DimensionalModel $copy */
    $copy = reload($wine);

    return $copy->getDimensionalValues();
}

/**
 * The value rows left for a model key (table and shared storage; JSON
 * storage keeps its values in the model's row).
 *
 * @param  class-string<Model&DimensionalModel>  $class
 */
function leftoverValues(string $class, int|string $key): int
{
    $model = (new $class)->forceFill([(new $class)->getKeyName() => $key]);

    return method_exists($model, 'dimensionalValues') ? $model->dimensionalValues()->count() : 0;
}

/**
 * The stored rows of a value table: coordinate => non-null columns, JSON
 * columns decoded.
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

        // Engines format stored JSON differently (MySQL adds spaces).
        if (isset($values['bottle'])) {
            $values['bottle'] = json_decode($values['bottle'], true, flags: JSON_THROW_ON_ERROR);
        }

        $rows[$row->coordinate] = $values;
    }

    return $rows;
}

/**
 * The variants configuration of the tests: the variant wines, serving the
 * markets default, germany and russia, and the locales en, de and ka.
 *
 * @return array<string, mixed>
 */
function variantsConfig(): array
{
    return [
        'variants.models' => [VariantWine::class, VariantJsonWine::class, VariantSharedWine::class, VariantSoftJsonWine::class, VariantUlidSharedWine::class],
        'variants.served' => ['market' => ['default', 'germany', 'russia'], 'locale' => ['en', 'de', 'ka']],
        'variants.schema_path' => variantsSchemaPath(),
    ];
}

/**
 * One directory for the generated schema classes of the process, so the
 * migrations generated once per process (TestCase::generateMigrations())
 * keep matching the configuration.
 */
function variantsSchemaPath(): string
{
    static $path = null;

    return $path ??= TestCase::temporaryDirectory();
}

/**
 * The model's rows in one of its variants tables, keyed by context
 * ("de", "germany", "de|germany"), without the owner column.
 *
 * @return array<string, array<string, mixed>>
 */
function variantRows(Model $wine, string $set): array
{
    $table = app(VariantRegistry::class)->layout($wine::class)->tables[$set];
    $ids = app(DimensionIds::class);
    $rows = [];

    foreach (DB::table($table->name)->where($table->ownerColumn, $wine->getKey())->get() as $row) {
        $row = (array) $row;
        $context = [];

        foreach ($table->dimensions as $dimension) {
            $context[] = $ids->value($dimension, (int) $row["{$dimension}_id"]);
            unset($row["{$dimension}_id"]);
        }

        unset($row[$table->ownerColumn]);
        $rows[implode('|', $context)] = array_filter($row, static fn (mixed $value): bool => $value !== null);
    }

    ksort($rows);

    return $rows;
}
