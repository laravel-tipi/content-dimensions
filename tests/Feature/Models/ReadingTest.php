<?php

declare(strict_types=1);

use Tipi\ContentDimensions\Coordinate;
use Tipi\ContentDimensions\Exceptions\AttributeNotDimensionalException;
use Tipi\ContentDimensions\Exceptions\DimensionNotFoundException;
use Tipi\ContentDimensions\Exceptions\InvalidCoordinateException;
use Tipi\ContentDimensions\Exceptions\MissingDimensionalValueException;
use Tipi\ContentDimensions\Tests\Fixtures\Models\Wine;

beforeEach(function (): void {
    useMarket('germany');
    useLocale('de');
});

it('reads at the current coordinate', function (): void {
    $wine = reload(wine([
        'locale:de' => ['name' => 'Saperawi'],
        'locale:de|market:germany' => ['bottle_name' => 'Saperawi DE'],
        'market:germany' => ['volume' => 750],
    ]));

    expect($wine->name)->toBe('Saperawi')
        ->and($wine->bottle_name)->toBe('Saperawi DE')
        ->and($wine->volume)->toBe(750)
        ->and($wine->back_label)->toBeNull();
});

it('falls back along the candidates', function (): void {
    $wine = reload(wine([
        'locale:en' => ['name' => 'Saperavi'],
        'locale:en|market:default' => ['bottle_name' => 'Saperavi'],
        'market:europe' => ['volume' => 700],
    ]));

    expect($wine->name)->toBe('Saperavi')
        ->and($wine->bottle_name)->toBe('Saperavi')
        ->and($wine->volume)->toBe(700);
});

it('prefers the candidate the fallback order puts first', function (): void {
    $wine = reload(wine([
        'locale:de|market:default' => ['bottle_name' => 'German, any market'],
        'locale:en|market:germany' => ['bottle_name' => 'English, Germany'],
    ]));

    // The market gives way first.
    expect($wine->bottle_name)->toBe('German, any market');

    $this->configureDimensions(['fallback_order' => ['locale', 'market']]);
    useMarket('germany');
    useLocale('de');

    expect(reload($wine)->bottle_name)->toBe('English, Germany');
});

it('follows the context', function (): void {
    $wine = reload(wine([
        'locale:de' => ['name' => 'Saperawi'],
        'locale:ka' => ['name' => 'საფერავი'],
        'market:usa' => ['volume' => 750],
        'market:default' => ['volume' => 700],
    ]));

    expect(dimensions()->within(['locale' => 'ka', 'market' => 'usa'], fn (): array => [$wine->name, $wine->volume]))
        ->toBe(['საფერავი', 750])
        ->and([$wine->name, $wine->volume])->toBe(['Saperawi', 700]);
});

it('leaves plain attributes to Eloquent', function (): void {
    $wine = reload(wine(['locale:de' => ['name' => 'Saperawi']], ['abv' => 13.5]));

    expect((float) $wine->abv)->toBe(13.5);
});

it('applies the row model casts', function (): void {
    $wine = reload(wine(['market:germany' => ['volume' => 750, 'bottle' => ['shape' => 'burgundy']]]));

    expect($wine->volume)->toBe(750)
        ->and($wine->bottle)->toBe(['shape' => 'burgundy']);
});

it('reads exactly what is stored, or with fallback', function (): void {
    $wine = reload(wine([
        'locale:en|market:default' => ['bottle_name' => 'Saperavi'],
        'locale:de|market:eu' => ['bottle_name' => 'Saperawi EU'],
    ]));

    expect($wine->getDimensionalValue('bottle_name'))->toBeNull()
        ->and($wine->getDimensionalValue('bottle_name', fallback: true))->toBe('Saperawi EU')
        ->and($wine->getDimensionalValue('bottle_name', ['market' => 'eu']))->toBe('Saperawi EU')
        ->and($wine->getDimensionalValue('bottle_name', ['market' => 'usa', 'locale' => 'en'], fallback: true))->toBe('Saperavi')
        ->and($wine->getDimensionalValue('bottle_name', Coordinate::of(['market' => 'default', 'locale' => 'en'])))->toBe('Saperavi');
});

it('ignores given values the attribute does not vary by', function (): void {
    $wine = reload(wine(['locale:de' => ['name' => 'Saperawi']]));

    expect($wine->getDimensionalValue('name', ['market' => 'usa']))->toBe('Saperawi');
});

it('resolves where a value came from', function (): void {
    $wine = reload(wine([
        'locale:de' => ['name' => 'Saperawi'],
        'locale:en|market:default' => ['bottle_name' => 'Saperavi'],
    ]));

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
});

it('tells whether a value is stored exactly', function (): void {
    $wine = reload(wine(['locale:en' => ['name' => 'Saperavi']]));

    expect($wine->hasDimensionalValue('name'))->toBeFalse()
        ->and($wine->hasDimensionalValue('name', ['locale' => 'en']))->toBeTrue();
});

it('fails on missing values when asked to', function (): void {
    $wine = reload(wine(['locale:en' => ['name' => 'Saperavi']]));

    expect($wine->getDimensionalValueOrFail('name', fallback: true))->toBe('Saperavi')
        ->and(fn () => $wine->getDimensionalValueOrFail('name'))
        ->toThrow(MissingDimensionalValueException::class, 'has no value for [name] at [locale:de].')
        ->and(fn () => $wine->getDimensionalValueOrFail('back_label', fallback: true))
        ->toThrow(MissingDimensionalValueException::class, 'at [locale:de|market:germany] or any of its fallbacks');
});

it('lists every value by coordinate, including unsaved changes', function (): void {
    $wine = reload(wine([
        'market:germany' => ['volume' => 750],
        'locale:de' => ['name' => 'Saperawi'],
        'locale:de|market:germany' => ['back_label' => 'Trocken', 'bottle_name' => 'Saperawi DE'],
    ]));

    $wine->name = null;
    $wine->at(market: 'eu')->volume = 700;

    expect($wine->getDimensionalValues())->toBe([
        'locale:de|market:germany' => ['bottle_name' => 'Saperawi DE', 'back_label' => 'Trocken'],
        'market:eu' => ['volume' => 700],
        'market:germany' => ['volume' => 750],
    ]);
});

it('reads through at() like within()', function (): void {
    $wine = reload(wine([
        'locale:en|market:default' => ['bottle_name' => 'Saperavi'],
        'market:usa' => ['volume' => 750],
    ], ['abv' => 13.5]));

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
});

it('validates the values given to at()', function (array|string $at, string $exception): void {
    expect(fn () => (new Wine)->at(...(array) $at))->toThrow($exception);
})->with([
    'unknown value' => [['market' => 'mars'], InvalidCoordinateException::class],
    'unknown dimension' => [['channel' => 'web'], DimensionNotFoundException::class],
    'malformed value' => [['locale' => 'a|b'], InvalidCoordinateException::class],
    'positional value' => ['germany', InvalidCoordinateException::class],
]);

it('rejects explicit access to plain attributes', function (): void {
    (new Wine)->getDimensionalValue('abv');
})->throws(AttributeNotDimensionalException::class);

it('lists its dimensional attributes', function (): void {
    $wine = new Wine;

    expect($wine->getDimensionalAttributes())->toEqualCanonicalizing(['name', 'bottle_name', 'back_label', 'volume', 'bottle'])
        ->and($wine->isDimensionalAttribute('volume'))->toBeTrue()
        ->and($wine->isDimensionalAttribute('abv'))->toBeFalse()
        ->and($wine->getModelDimensions())->toBe(dimensions()->model(Wine::class));
});
