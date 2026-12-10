<?php

declare(strict_types=1);

use Tipi\ContentDimensions\Exceptions\UnservedContextException;
use Tipi\ContentDimensions\Tests\Fixtures\Models\VariantJsonWine;
use Tipi\ContentDimensions\Tests\Fixtures\Models\VariantSharedWine;
use Tipi\ContentDimensions\Tests\Fixtures\Models\VariantWine;
use Tipi\ContentDimensions\Variants\VariantScope;

/*
 | Queries of HasVariants models compare copied attributes (name, volume,
 | bottle_name) by their variant column at the context.
 */

beforeEach(function (): void {
    $this->useVariants();
    useMarket('default');
    useLocale('en');
});

dataset('variant storages', [
    'table' => VariantWine::class,
    'json' => VariantJsonWine::class,
    'shared' => VariantSharedWine::class,
]);

/**
 * Three wines: Kisi (no volume), Mukuzani (750, 700 in Europe), Saperavi
 * (750; German name Saperawi; 500 in Germany).
 *
 * @param  class-string  $class
 * @return array<string, int|string> Name => key.
 */
function variantCatalog(string $class): array
{
    $wines = [
        'Saperavi' => ['locale:en' => ['name' => 'Saperavi'], 'locale:de' => ['name' => 'Saperawi'], 'market:default' => ['volume' => 750], 'market:germany' => ['volume' => 500]],
        'Kisi' => ['locale:en' => ['name' => 'Kisi'], 'locale:en|market:default' => ['bottle_name' => 'Amphora', 'back_label' => 'Amber wine']],
        'Mukuzani' => ['locale:en' => ['name' => 'Mukuzani'], 'market:default' => ['volume' => 750], 'market:europe' => ['volume' => 700]],
    ];

    return array_map(static fn (array $values): int|string => wine($values, class: $class)->getKey(), $wines);
}

it('filters by the value the context resolves', function (string $class): void {
    variantCatalog($class);

    expect($class::query()->whereDimensional('name', '=', 'Saperavi')->pluck('id')->count())->toBe(1);

    useLocale('de');

    expect($class::query()->whereDimensional('name', '=', 'Saperawi')->count())->toBe(1)
        ->and($class::query()->whereDimensional('name', '=', 'Kisi')->count())->toBe(1);

    useLocale('ka');
    useMarket('germany');

    expect($class::query()->whereDimensional('volume', '=', 700)->get()->map->name->all())->toBe(['Mukuzani'])
        ->and($class::query()->whereDimensional('volume', '<', 750)->orderByDimensional('name')->get()->map->name->all())->toBe(['Mukuzani', 'Saperavi'])
        ->and($class::query()->whereDimensional('volume', '=', null)->get()->map->name->all())->toBe(['Kisi']);
})->with('variant storages');

it('sorts by the value the context resolves, missing values last', function (string $class): void {
    variantCatalog($class);
    useMarket('germany');
    useLocale('de');

    expect($class::query()->orderByDimensional('name')->get()->map->name->all())->toBe(['Kisi', 'Mukuzani', 'Saperawi'])
        ->and($class::query()->orderByDimensional('volume', 'desc')->orderByDimensional('name')->get()->map->name->all())->toBe(['Mukuzani', 'Saperawi', 'Kisi'])
        ->and($class::query()->orderByDimensional('volume')->get()->map->name->all())->toBe(['Saperawi', 'Mukuzani', 'Kisi']);
})->with('variant storages');

it('compares with lists and patterns', function (string $class): void {
    variantCatalog($class);

    expect($class::query()->whereDimensionalIn('volume', [700, 750])->count())->toBe(2)
        ->and($class::query()->whereDimensionalNotIn('volume', [700])->count())->toBe(2)
        ->and($class::query()->whereDimensional('name', 'like', '%avi')->count())->toBe(1)
        ->and($class::query()->whereDimensional('bottle_name', '=', 'Amphora')->count())->toBe(1)
        ->and($class::query()->whereDimensional('name', '=', 'Kisi')->orWhereDimensional('volume', '=', 750)->count())->toBe(3);
})->with('variant storages');

it('sorts without the scope, keeping models missing at the context', function (string $class): void {
    variantCatalog($class);
    wine(['locale:de' => ['name' => 'Nur Deutsch']], class: $class);

    $query = $class::query()->withoutGlobalScope(VariantScope::class)->orderByDimensional('name');

    expect($query->count())->toBe(4)
        ->and($query->get())->toHaveCount(4)
        ->and($class::query()->orderByDimensional('name')->get())->toHaveCount(3);
})->with('variant storages');

it('sorts by an attribute that may be missing through a left join', function (string $class): void {
    variantCatalog($class);
    useMarket('germany');

    $query = $class::query()->orderByDimensional('volume', 'desc');

    expect(strtolower($query->toSql()))->toContain('left join')
        ->and($query->get()->map->name->all())->toBe(['Mukuzani', 'Saperavi', 'Kisi']);
})->with('variant storages');

it('filters in nested and alternative groups', function (string $class): void {
    variantCatalog($class);

    $query = $class::query()
        ->where(fn ($query) => $query->whereDimensional('name', 'like', '%Golden%')->orWhereDimensional('volume', '=', 750))
        ->orderByDimensional('name');

    expect($query->get()->map->name->all())->toBe(['Mukuzani', 'Saperavi'])
        ->and($query->paginate(1)->total())->toBe(2);
})->with('variant storages');

it('queries another context explicitly', function (string $class): void {
    variantCatalog($class);

    expect($class::query()->whereDimensional('name', '=', 'Saperawi', at: ['locale' => 'de'])->count())->toBe(1)
        ->and($class::query()->whereDimensional('volume', '=', 700, at: ['market' => 'germany'])->count())->toBe(1);
})->with('variant storages');

it('sorts through a join, keeping the model\'s columns', function (string $class): void {
    variantCatalog($class);
    $query = $class::query()->whereDimensional('name', 'like', 'S%')->orderByDimensional('name')->orderByDimensional('name', 'desc')->whereDimensional('volume', '>', 0);

    // An inner join: name is required, so every model found has a row. It
    // also stands for the required-attribute check.
    $sql = strtolower($query->toSql());
    $table = $class::query()->getModel()->getTable() === 'wines' ? 'wine_locale_variants' : str_replace('wines', 'wine', $class::query()->getModel()->getTable()).'_locale_variants';

    // The join and the name filter; no separate required check.
    expect(substr_count($sql, 'inner join'))->toBe(1)
        ->and(substr_count($sql, $table))->toBe(2)
        ->and($query->paginate(10)->total())->toBe(1)
        ->and($query->first()->getKey())->not->toBeNull()
        ->and($query->first()->name)->toBe('Saperavi');
})->with('variant storages');

it('queries attributes that are only pointed at read time', function (string $class): void {
    variantCatalog($class);

    $query = $class::query()->whereDimensional('back_label', '=', 'Amber wine');

    expect(strtolower($query->toSql()))->not->toContain('left join')
        ->and($query->count())->toBe(1);
})->with('variant storages');

it('compares exactly at the coordinate without fallback', function (string $class): void {
    variantCatalog($class);
    useLocale('ka');

    expect($class::query()->whereDimensional('name', '=', 'Saperavi')->count())->toBe(1)
        ->and($class::query()->whereDimensional('name', '=', 'Saperavi', fallback: false)->count())->toBe(0);
})->with('variant storages');

it('refuses to query a context that is not served', function (string $class): void {
    variantCatalog($class);
    useMarket('usa');

    $class::query()->whereDimensional('volume', '=', 750)->count();
})->with('variant storages')->throws(UnservedContextException::class);
