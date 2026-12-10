<?php

declare(strict_types=1);

use Tipi\ContentDimensions\Exceptions\AttributeNotDimensionalException;
use Tipi\ContentDimensions\Exceptions\InvalidCoordinateException;

/*
 | Writing and reading helpers: syncDimensionalValues(),
 | fillDimensionalAttributes(), getDimensionalValuesOf(),
 | missingDimensionalValues() and getDimensionalChanges().
 */

it('fills values keyed by attribute', function (string $class): void {
    $wine = wine(class: $class);

    $wine->fillDimensionalAttributes([
        'name' => ['locale:en' => 'Saperavi', 'locale:de' => 'Saperawi'],
        'volume' => ['market:default' => 750],
    ])->save();

    expect(stored($wine))->toBe([
        'locale:de' => ['name' => 'Saperawi'],
        'locale:en' => ['name' => 'Saperavi'],
        'market:default' => ['volume' => 750],
    ]);
})->with('storages');

it('checks every value before filling any', function (): void {
    $wine = wine(['locale:en' => ['name' => 'Saperavi']]);

    expect(fn () => $wine->fillDimensionalAttributes(['name' => ['locale:de' => 'Saperawi'], 'volume' => ['locale:en' => 750]]))
        ->toThrow(InvalidCoordinateException::class)
        ->and($wine->getDirtyDimensionalValues())->toBe([]);
});

it('replaces one attribute\'s values', function (string $class): void {
    $wine = wine([
        'locale:en' => ['name' => 'Saperavi'],
        'locale:de' => ['name' => 'Saperawi'],
        'locale:ka' => ['name' => 'Saperavi KA'],
        'market:default' => ['volume' => 750],
    ], class: $class);

    $wine->syncDimensionalValues('name', ['locale:en' => 'Saperavi Reserve', 'locale:de' => 'Saperawi'])->save();

    expect(stored($wine))->toBe([
        'locale:de' => ['name' => 'Saperawi'],
        'locale:en' => ['name' => 'Saperavi Reserve'],
        'market:default' => ['volume' => 750],
    ]);
})->with('storages');

it('changes nothing when a key is invalid', function (): void {
    $wine = wine(['locale:en' => ['name' => 'Saperavi'], 'locale:de' => ['name' => 'Saperawi']]);

    expect(fn () => $wine->syncDimensionalValues('name', ['locale:en' => 'Saperavi', 'market:default' => 'x']))
        ->toThrow(InvalidCoordinateException::class)
        ->and($wine->getDirtyDimensionalValues())->toBe([]);
});

it('reads one attribute\'s values, unsaved changes included', function (): void {
    $wine = wine(['locale:en' => ['name' => 'Saperavi'], 'locale:de' => ['name' => 'Saperawi'], 'market:default' => ['volume' => 750]]);
    $wine->setDimensionalValue('name', ['locale' => 'ka'], 'Saperavi KA')->forgetDimensionalValue('name', ['locale' => 'de']);

    expect($wine->getDimensionalValuesOf('name'))->toBe(['locale:en' => 'Saperavi', 'locale:ka' => 'Saperavi KA']);
});

it('rejects attributes that are not dimensional', function (): void {
    wine()->getDimensionalValuesOf('abv');
})->throws(AttributeNotDimensionalException::class);

it('lists the contexts where a value is missing', function (string $class): void {
    $wine = wine(['locale:en' => ['name' => 'Saperavi'], 'locale:de|market:germany' => ['bottle_name' => 'Klassik']], class: $class);

    expect(keys($wine->missingDimensionalValues('name', [['locale' => 'en'], ['locale' => 'de'], ['locale' => 'ka']])))->toBe(['locale:de', 'locale:ka'])
        ->and(keys($wine->missingDimensionalValues('bottle_name', [['market' => 'germany', 'locale' => 'de'], ['market' => 'russia', 'locale' => 'de']])))
        ->toBe(['locale:de|market:russia']);
})->with('storages');

it('reports what the last save wrote', function (string $class): void {
    $wine = wine(['locale:en' => ['name' => 'Saperavi'], 'locale:de' => ['name' => 'Saperawi']], class: $class);

    expect($wine->getDimensionalChanges())->toBe([
        'locale:de' => ['name' => [null, 'Saperawi']],
        'locale:en' => ['name' => [null, 'Saperavi']],
    ]);

    $wine->setDimensionalValue('name', ['locale' => 'en'], 'Saperavi Reserve')->forgetDimensionalValue('name', ['locale' => 'de'])->save();

    expect($wine->getDimensionalChanges())->toBe([
        'locale:de' => ['name' => ['Saperawi', null]],
        'locale:en' => ['name' => ['Saperavi', 'Saperavi Reserve']],
    ]);

    $wine->abv = 13.5;
    $wine->save();

    expect($wine->getDimensionalChanges())->toBe([]);
})->with('storages');

it('reports the changes to "saved" listeners', function (string $class): void {
    $seen = null;
    $class::saved(static function ($wine) use (&$seen): void {
        $seen = $wine->getDimensionalChanges();
    });

    wine(['locale:en' => ['name' => 'Saperavi']], class: $class);

    expect($seen)->toBe(['locale:en' => ['name' => [null, 'Saperavi']]]);
})->with('storages');
