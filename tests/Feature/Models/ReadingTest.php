<?php

declare(strict_types=1);

use Tipi\ContentDimensions\Coordinate;
use Tipi\ContentDimensions\Exceptions\AttributeNotDimensionalException;
use Tipi\ContentDimensions\Exceptions\DimensionNotFoundException;
use Tipi\ContentDimensions\Exceptions\InvalidCoordinateException;
use Tipi\ContentDimensions\Exceptions\MissingDimensionalValueException;

beforeEach(function (): void {
    useMarket('germany');
    useLocale('de');
});

it('reads at the current coordinate', function (string $class): void {
    $wine = reload(wine([
        'locale:de' => ['name' => 'Saperawi'],
        'locale:de|market:germany' => ['bottle_name' => 'Saperawi DE'],
        'market:germany' => ['volume' => 750],
    ], class: $class));

    expect($wine->name)->toBe('Saperawi')
        ->and($wine->bottle_name)->toBe('Saperawi DE')
        ->and($wine->volume)->toBe(750)
        ->and($wine->back_label)->toBeNull();
})->with('storages');

it('falls back along the candidates', function (string $class): void {
    $wine = reload(wine([
        'locale:en' => ['name' => 'Saperavi'],
        'locale:en|market:default' => ['bottle_name' => 'Saperavi'],
        'market:europe' => ['volume' => 700],
    ], class: $class));

    expect($wine->name)->toBe('Saperavi')
        ->and($wine->bottle_name)->toBe('Saperavi')
        ->and($wine->volume)->toBe(700);
})->with('storages');

it('prefers the candidate the fallback order puts first', function (string $class): void {
    $wine = reload(wine([
        'locale:de|market:default' => ['bottle_name' => 'German, any market'],
        'locale:en|market:germany' => ['bottle_name' => 'English, Germany'],
    ], class: $class));

    // The market gives way first.
    expect($wine->bottle_name)->toBe('German, any market');

    $this->configureDimensions(['fallback_order' => ['locale', 'market']]);
    useMarket('germany');
    useLocale('de');

    expect(reload($wine)->bottle_name)->toBe('English, Germany');
})->with('storages');

it('follows the context', function (string $class): void {
    $wine = reload(wine([
        'locale:de' => ['name' => 'Saperawi'],
        'locale:ka' => ['name' => 'საფერავი'],
        'market:usa' => ['volume' => 750],
        'market:default' => ['volume' => 700],
    ], class: $class));

    expect(dimensions()->within(['locale' => 'ka', 'market' => 'usa'], fn (): array => [$wine->name, $wine->volume]))
        ->toBe(['საფერავი', 750])
        ->and([$wine->name, $wine->volume])->toBe(['Saperawi', 700]);
})->with('storages');

it('leaves plain attributes to Eloquent', function (string $class): void {
    $wine = reload(wine(['locale:de' => ['name' => 'Saperawi']], ['abv' => 13.5], $class));

    expect((float) $wine->abv)->toBe(13.5);
})->with('storages');

it('reads typed values', function (string $class): void {
    $wine = reload(wine(['market:germany' => ['volume' => 750, 'bottle' => ['shape' => 'burgundy']]], class: $class));

    expect($wine->volume)->toBe(750)
        ->and($wine->bottle)->toBe(['shape' => 'burgundy']);
})->with('storages');

it('reads exactly what is stored, or with fallback', function (string $class): void {
    $wine = reload(wine([
        'locale:en|market:default' => ['bottle_name' => 'Saperavi'],
        'locale:de|market:eu' => ['bottle_name' => 'Saperawi EU'],
    ], class: $class));

    expect($wine->getDimensionalValue('bottle_name'))->toBeNull()
        ->and($wine->getDimensionalValue('bottle_name', fallback: true))->toBe('Saperawi EU')
        ->and($wine->getDimensionalValue('bottle_name', ['market' => 'eu']))->toBe('Saperawi EU')
        ->and($wine->getDimensionalValue('bottle_name', ['market' => 'usa', 'locale' => 'en'], fallback: true))->toBe('Saperavi')
        ->and($wine->getDimensionalValue('bottle_name', Coordinate::of(['market' => 'default', 'locale' => 'en'])))->toBe('Saperavi');
})->with('storages');

it('ignores given values the attribute does not vary by', function (string $class): void {
    $wine = reload(wine(['locale:de' => ['name' => 'Saperawi']], class: $class));

    expect($wine->getDimensionalValue('name', ['market' => 'usa']))->toBe('Saperawi');
})->with('storages');

it('resolves where a value came from', function (string $class): void {
    $wine = reload(wine([
        'locale:de' => ['name' => 'Saperawi'],
        'locale:en|market:default' => ['bottle_name' => 'Saperavi'],
    ], class: $class));

    $exact = $wine->resolveDimensionalValue('name');
    $fallback = $wine->resolveDimensionalValue('bottle_name');
    $missing = $wine->resolveDimensionalValue('back_label');

    expect($exact->isExact())->toBeTrue()
        ->and($exact->value)->toBe('Saperawi')
        ->and($exact->requested->key())->toBe('locale:de')
        ->and($fallback->isFallback())->toBeTrue()
        ->and($fallback->requested->key())->toBe('locale:de|market:germany')
        ->and($fallback->source?->key())->toBe('locale:en|market:default')
        ->and($missing->isMissing())->toBeTrue()
        ->and($missing->value)->toBeNull();
})->with('storages');

it('tells whether a value is stored exactly', function (string $class): void {
    $wine = reload(wine(['locale:en' => ['name' => 'Saperavi']], class: $class));

    expect($wine->hasDimensionalValue('name'))->toBeFalse()
        ->and($wine->hasDimensionalValue('name', ['locale' => 'en']))->toBeTrue();
})->with('storages');

it('fails on missing values when asked to', function (string $class): void {
    $wine = reload(wine(['locale:en' => ['name' => 'Saperavi']], class: $class));

    expect($wine->getDimensionalValueOrFail('name', fallback: true))->toBe('Saperavi')
        ->and(fn () => $wine->getDimensionalValueOrFail('name'))
        ->toThrow(MissingDimensionalValueException::class, 'has no value for [name] at [locale:de].')
        ->and(fn () => $wine->getDimensionalValueOrFail('back_label', fallback: true))
        ->toThrow(MissingDimensionalValueException::class, 'at [locale:de|market:germany] or any of its fallbacks');
})->with('storages');

it('lists every value by coordinate, including unsaved changes', function (string $class): void {
    $wine = reload(wine([
        'market:germany' => ['volume' => 750],
        'locale:de' => ['name' => 'Saperawi'],
        'locale:de|market:germany' => ['back_label' => 'Trocken', 'bottle_name' => 'Saperawi DE'],
    ], class: $class));

    $wine->name = null;
    $wine->at(market: 'eu')->volume = 700;

    expect($wine->getDimensionalValues())->toBe([
        'locale:de|market:germany' => ['bottle_name' => 'Saperawi DE', 'back_label' => 'Trocken'],
        'market:eu' => ['volume' => 700],
        'market:germany' => ['volume' => 750],
    ]);
})->with('storages');

it('reads through at() like within()', function (string $class): void {
    $wine = reload(wine([
        'locale:en|market:default' => ['bottle_name' => 'Saperavi'],
        'market:usa' => ['volume' => 750],
    ], ['abv' => 13.5], $class));

    $usa = $wine->at(market: 'usa', locale: 'en');

    expect($usa->volume)->toBe(750)
        ->and($usa->bottle_name)->toBe('Saperavi')
        ->and($usa->get('bottle_name', fallback: false))->toBeNull()
        ->and($usa->has('volume'))->toBeTrue()
        ->and($usa->resolve('bottle_name')->isFallback())->toBeTrue()
        ->and(isset($usa->volume))->toBeTrue()
        ->and(isset($usa->back_label))->toBeFalse()
        ->and((float) $usa->abv)->toBe(13.5)
        ->and($usa->coordinate()->key())->toBe('locale:en|market:usa')
        ->and($usa->model())->toBe($wine)
        ->and($wine->at(['market' => 'usa'])->volume)->toBe(750)
        ->and($wine->at(Coordinate::of(['market' => 'usa']))->volume)->toBe(750);
})->with('storages');

it('validates the values given to at()', function (string $class, array|string $at, string $exception): void {
    expect(fn () => (new $class)->at(...(array) $at))->toThrow($exception);
})->with('storages')->with([
    'unknown value' => [['market' => 'mars'], InvalidCoordinateException::class],
    'unknown dimension' => [['channel' => 'web'], DimensionNotFoundException::class],
    'malformed value' => [['locale' => 'a|b'], InvalidCoordinateException::class],
    'positional value' => ['germany', InvalidCoordinateException::class],
]);

it('rejects explicit access to plain attributes', function (string $class): void {
    (new $class)->getDimensionalValue('abv');
})->with('storages')->throws(AttributeNotDimensionalException::class);

it('lists its dimensional attributes', function (string $class): void {
    $wine = new $class;

    expect($wine->getDimensionalAttributes())->toEqualCanonicalizing(['name', 'bottle_name', 'back_label', 'volume', 'bottle', 'importer_id', 'sponsor_type', 'sponsor_id'])
        ->and($wine->isDimensionalAttribute('volume'))->toBeTrue()
        ->and($wine->isDimensionalAttribute('abv'))->toBeFalse()
        ->and($wine->getModelDimensions())->toBe(dimensions()->model($class));
})->with('storages');
