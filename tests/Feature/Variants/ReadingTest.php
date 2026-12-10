<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Model;
use Tipi\ContentDimensions\Exceptions\UnservedContextException;
use Tipi\ContentDimensions\Tests\Fixtures\Models\VariantJsonWine;
use Tipi\ContentDimensions\Tests\Fixtures\Models\VariantSharedWine;
use Tipi\ContentDimensions\Tests\Fixtures\Models\VariantWine;
use Tipi\ContentDimensions\Variants\VariantScope;

/*
 | Reads of HasVariants models: each value is read at the coordinate its
 | variant names, with no fallback at read time.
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
 * @param  class-string  $class
 */
function variantWine(string $class): Model
{
    return wine([
        'locale:en' => ['name' => 'Saperavi'],
        'locale:de' => ['name' => 'Saperawi'],
        'market:default' => ['volume' => 750, 'bottle' => ['shape' => 'bordeaux']],
        'market:europe' => ['volume' => 700],
        'locale:en|market:default' => ['bottle_name' => 'Classic', 'back_label' => 'A dry red.'],
        'locale:de|market:germany' => ['back_label' => 'Ein trockener Roter.'],
    ], class: $class);
}

/**
 * The wine as a query fetching several wines returns it: it reads through
 * its variant (a model fetched alone resolves at read time).
 */
function fetchedWithOthers(Model $wine): Model
{
    if ($wine::query()->withoutGlobalScopes()->count() < 2) {
        wine(['locale:en' => ['name' => 'Other']], class: $wine::class);
    }

    return $wine::query()->withoutGlobalScopes()->get()->firstWhere($wine->getKeyName(), $wine->getKey());
}

it('reads what the context resolves', function (string $class): void {
    $wine = variantWine($class);

    useMarket('germany');
    useLocale('ka');
    $read = fetchedWithOthers($wine);

    expect($read->name)->toBe('Saperavi')
        ->and($read->volume)->toBe(700)
        ->and($read->bottle)->toBe(['shape' => 'bordeaux'])
        ->and($read->bottle_name)->toBe('Classic')
        ->and($read->back_label)->toBe('A dry red.')
        ->and($read->importer_id)->toBeNull();

    useLocale('de');
    $read = fetchedWithOthers($wine);

    expect($read->name)->toBe('Saperawi')
        ->and($read->back_label)->toBe('Ein trockener Roter.')
        ->and($read->toArray())->toMatchArray(['name' => 'Saperawi', 'volume' => 700]);
})->with('variant storages');

it('reads exactly what read-time resolution reads, at every served context', function (string $class): void {
    $wine = variantWine($class);

    foreach (['default', 'germany', 'russia'] as $market) {
        foreach (['en', 'de', 'ka'] as $locale) {
            $at = ['market' => $market, 'locale' => $locale];
            $read = fetchedWithOthers($wine);

            foreach ($wine->getModelDimensions()->attributes() as $attribute) {
                expect($read->getDimensionalValue($attribute, $at, fallback: true))
                    ->toEqual($read->resolveDimensionalValue($attribute, $at)->value, "{$attribute} at {$market}, {$locale}");
            }
        }
    }
})->with('variant storages');

it('loads the variants of the models a query fetched together, at the first read', function (string $class): void {
    foreach (range(1, 5) as $ignored) {
        variantWine($class);
    }

    useLocale('de');
    $wines = null;
    $loading = countQueries(function () use (&$wines, $class): void {
        $wines = $class::query()->get();
    });
    $reading = countQueries(function () use ($wines): void {
        foreach ($wines as $wine) {
            [$wine->name, $wine->volume, $wine->bottle_name, $wine->back_label];
        }
    });

    // Fetching costs nothing more. The first read loads the batch: one
    // query per variants table, and the stored values the variants point
    // to (storages with value rows).
    expect($loading)->toBe(1)
        ->and($reading)->toBe($class === VariantJsonWine::class ? 3 : 4)
        ->and($wines->pluck('name')->all())->toBe(array_fill(0, 5, 'Saperawi'));
})->with('variant storages');

it('loads nothing for models whose dimensional attributes are never read', function (string $class): void {
    variantWine($class);

    expect(countQueries(fn () => $class::query()->get()->map->getKey()))->toBe(1);
})->with('variant storages');

it('reads another context through its variant', function (string $class): void {
    $wine = fetchedWithOthers(variantWine($class));

    expect(dimensions()->within(['locale' => 'de'], fn (): ?string => $wine->name))->toBe('Saperawi')
        ->and($wine->getDimensionalValue('volume', ['market' => 'russia'], fallback: true))->toBe(750)
        ->and($wine->name)->toBe('Saperavi');
})->with('variant storages');

it('reads unsaved changes as they are', function (string $class): void {
    $wine = fetchedWithOthers(variantWine($class));
    $wine->setDimensionalValue('name', ['locale' => 'en'], 'Saperavi Reserve');

    expect($wine->name)->toBe('Saperavi Reserve');

    useLocale('ka');

    expect($wine->name)->toBe('Saperavi Reserve');
})->with('variant storages');

it('reads what a save just wrote', function (string $class): void {
    $wine = fetchedWithOthers(variantWine($class));
    useLocale('ka');
    expect($wine->name)->toBe('Saperavi');

    $wine->setDimensionalValue('name', ['locale' => 'ka'], 'Saperavi KA')->save();

    expect($wine->name)->toBe('Saperavi KA');
})->with('variant storages');

it('finds a model only where it has its required attributes', function (string $class): void {
    $wine = wine(['locale:de' => ['name' => 'Saperawi'], 'market:default' => ['volume' => 750]], class: $class);

    expect($class::query()->find($wine->getKey()))->toBeNull()
        ->and($class::query()->count())->toBe(0)
        ->and($class::query()->withoutGlobalScope(VariantScope::class)->count())->toBe(1);

    useLocale('de');

    expect($class::query()->find($wine->getKey())?->name)->toBe('Saperawi')
        ->and($class::query()->count())->toBe(1);
})->with('variant storages');

it('throws at a context that is not served', function (string $class, bool $alone): void {
    $wine = $alone ? reload(variantWine($class)) : fetchedWithOthers(variantWine($class));
    useMarket('usa');

    $wine->volume;
})->with('variant storages')->with(['alone' => true, 'with others' => false])->throws(UnservedContextException::class, 'not served');

it('resolves a model fetched alone at read time, without loading its variant', function (string $class): void {
    $wine = variantWine($class);
    useLocale('ka');
    $read = reload($wine);

    expect(countQueries(fn () => $read->name))->toBe($class === VariantJsonWine::class ? 0 : 1)
        ->and($read->name)->toBe('Saperavi');
})->with('variant storages');

it('resolves at read time where configured', function (string $class): void {
    $this->configureDimensions(['variants.unserved' => 'resolve']);
    $wine = variantWine($class);

    useMarket('usa');
    useLocale('ka');

    expect(reload($wine)->volume)->toBe(750)
        ->and(reload($wine)->name)->toBe('Saperavi');
})->with('variant storages');

it('reads a new model at read time', function (string $class): void {
    $wine = new $class;
    $wine->setDimensionalValue('name', ['locale' => 'en'], 'Saperavi');

    useLocale('ka');

    expect($wine->name)->toBe('Saperavi');
})->with('variant storages');

it('serializes a model without the models fetched with it', function (string $class): void {
    variantWine($class);
    variantWine($class);
    $wine = $class::query()->get()->first();
    $wine->name;

    $copy = unserialize(serialize($wine));

    expect(serialize($wine))->not->toContain('VariantBatch')
        ->and($copy->name)->toBe('Saperavi');
})->with('variant storages');

it('reads again from its variant after a refresh', function (string $class): void {
    $wine = fetchedWithOthers(variantWine($class));
    expect($wine->name)->toBe('Saperavi');

    $other = reload($wine);
    $other->setDimensionalValue('name', ['locale' => 'en'], 'Saperavi Reserve')->save();

    expect($wine->refresh()->name)->toBe('Saperavi Reserve');
})->with('variant storages');
