<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Schema;
use Tipi\ContentDimensions\Exceptions\InvalidDimensionalModelException;
use Tipi\ContentDimensions\Schemas\DimensionValueSchema;
use Tipi\ContentDimensions\Tests\Fixtures\Models\VariantJsonWine;
use Tipi\ContentDimensions\Tests\Fixtures\Models\VariantSharedWine;
use Tipi\ContentDimensions\Tests\Fixtures\Models\VariantWine;
use Tipi\ContentDimensions\Tests\Fixtures\Models\Wine;
use Tipi\ContentDimensions\Variants\VariantColumn;
use Tipi\ContentDimensions\Variants\VariantRegistry;
use Tipi\DbSchema\SchemaRegistry;

/*
 | The variants tables of HasVariants models: derived from the
 | declarations, declared with laravel-tipi/db-schema, created by
 | schema:generate.
 */

beforeEach(function (): void {
    $this->configureDimensions(variantsConfig());
});

it('groups the attributes by dimension set, one table each', function (): void {
    $layout = app(VariantRegistry::class)->layout(VariantWine::class);

    expect(array_keys($layout->tables))->toBe(['locale', 'locale,market', 'market'])
        ->and($layout->tables['locale']->name)->toBe('wine_locale_variants')
        ->and($layout->tables['locale']->attributes)->toBe(['name'])
        ->and($layout->tables['locale,market']->name)->toBe('wine_locale_market_variants')
        ->and($layout->tables['locale,market']->attributes)->toBe(['bottle_name', 'back_label'])
        ->and($layout->tables['market']->attributes)->toBe(['volume', 'bottle', 'importer_id', 'sponsor_type', 'sponsor_id'])
        ->and($layout->tables['market']->ownerColumn)->toBe('variant_wine_id')
        ->and($layout->tableOf('back_label')->name)->toBe('wine_locale_market_variants');
});

it('copies the indexed and copied attributes, typed by their casts', function (): void {
    $layout = app(VariantRegistry::class)->layout(VariantWine::class);

    expect(array_keys($layout->tables['locale']->copied))->toBe(['name'])
        ->and($layout->tables['locale']->copied['name']->type)->toBe('string')
        ->and($layout->tables['locale']->indexed)->toBe(['name'])
        ->and($layout->tables['locale']->required)->toBe(['name'])
        ->and(array_keys($layout->tables['locale,market']->copied))->toBe(['bottle_name'])
        ->and($layout->tables['locale,market']->indexed)->toBe([])
        ->and($layout->tables['market']->copied['volume']->type)->toBe('bigInteger')
        ->and($layout->requiredTables())->toHaveCount(1);
});

it('names the tables after each model\'s table', function (string $class, string $table): void {
    expect(app(VariantRegistry::class)->layout($class)->tables['locale']->name)->toBe($table);
})->with([
    'json' => [VariantJsonWine::class, 'json_wine_locale_variants'],
    'shared' => [VariantSharedWine::class, 'shared_wine_locale_variants'],
]);

it('rejects models without HasVariants', function (): void {
    app(VariantRegistry::class)->layout(Wine::class);
})->throws(InvalidDimensionalModelException::class, 'HasVariants');

it('rejects attributes whose dimensions are not served', function (): void {
    $this->configureDimensions(['variants.served' => ['market' => ['default']]]);

    app(VariantRegistry::class)->layout(VariantWine::class);
})->throws(InvalidDimensionalModelException::class, 'varies by [locale], which has no served values');

it('registers the generated schemas with db-schema', function (): void {
    $classes = app(SchemaRegistry::class)->classes();
    $generated = array_values(array_filter($classes, static fn (string $class): bool => str_starts_with($class, 'Tipi\\ContentDimensions\\Generated\\')));

    expect($classes)->toContain(DimensionValueSchema::class)
        ->and($generated)->toHaveCount(15)
        ->and(implode(' ', $generated))->toContain('\\WineLocaleVariants_', '\\WineLocaleMarketVariants_', '\\WineMarketVariants_', '\\JsonWineLocaleVariants_');
});

it('registers nothing without models', function (): void {
    $this->configureDimensions(['variants.models' => []]);

    expect(app(SchemaRegistry::class)->classes())->not->toContain(DimensionValueSchema::class);
});

it('creates the tables with schema:generate', function (): void {
    $this->useVariants();

    expect(Schema::getColumnListing('wine_locale_variants'))->toEqualCanonicalizing(['locale_id', 'variant_wine_id', 'name', 'name_src'])
        ->and(Schema::getColumnListing('wine_market_variants'))->toEqualCanonicalizing([
            'market_id', 'variant_wine_id', 'volume', 'volume_src', 'bottle_src', 'importer_id_src', 'sponsor_type_src', 'sponsor_id_src',
        ])
        ->and(Schema::getColumnListing('wine_locale_market_variants'))->toEqualCanonicalizing([
            'locale_id', 'market_id', 'variant_wine_id', 'bottle_name', 'bottle_name_src', 'back_label_src',
        ])
        ->and(Schema::getColumnListing('tipi_dimension_values'))->toEqualCanonicalizing(['id', 'dimension', 'value']);

    $indexes = collect(Schema::getIndexes('wine_locale_variants'));

    expect($indexes->firstWhere('primary', true)['columns'])->toBe(['locale_id', 'variant_wine_id'])
        ->and($indexes->firstWhere('name', 'wine_locale_variants_name')['columns'])->toBe(['locale_id', 'name', 'variant_wine_id'])
        ->and($indexes->firstWhere('name', 'wine_locale_variants_owner')['columns'])->toBe(['variant_wine_id']);
});

it('maps casts to copied columns', function (?string $cast, ?array $column): void {
    $mapped = VariantColumn::forCast($cast);

    expect($mapped === null ? null : [$mapped->type, $mapped->length, $mapped->precision, $mapped->scale])->toBe($column);
})->with([
    'no cast' => [null, ['string', 255, null, null]],
    'string:500' => ['string:500', ['string', 500, null, null]],
    'integer' => ['integer', ['bigInteger', null, null, null]],
    'decimal:2' => ['decimal:2', ['decimal', null, 20, 2]],
    'boolean' => ['boolean', ['boolean', null, null, null]],
    'datetime' => ['datetime', ['dateTime', null, null, null]],
    'array: not copyable' => ['array', null],
    'string:0: not a length' => ['string:0', null],
]);
