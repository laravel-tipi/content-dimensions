<?php

declare(strict_types=1);

use Tipi\ContentDimensions\Coordinate;
use Tipi\ContentDimensions\Exceptions\AttributeNotDimensionalException;
use Tipi\ContentDimensions\Exceptions\ImplicitWriteNotAllowedException;
use Tipi\ContentDimensions\Exceptions\InvalidCoordinateException;
use Tipi\ContentDimensions\Tests\Fixtures\Dimensions\MarketDimension;

beforeEach(function (): void {
    useMarket('germany');
    useLocale('de');
});

it('writes implicitly when every dimension allows it', function (string $class): void {
    $wine = new $class;
    $wine->name = 'Saperawi';
    $wine->save();

    expect(stored($wine))->toBe(['locale:de' => ['name' => 'Saperawi']])
        ->and(reload($wine)->name)->toBe('Saperawi');
})->with('storages');

it('refuses implicit writes of attributes with a dimension that forbids them', function (string $class, string $how): void {
    $write = match ($how) {
        'assignment' => function () use ($class): void {
            $wine = new $class;
            $wine->volume = 750;
        },
        'constructor' => fn () => new $class(['volume' => 750]),
        'fill' => fn () => (new $class)->fill(['volume' => 750]),
    };

    expect($write)->toThrow(ImplicitWriteNotAllowedException::class, "Attribute [volume] of [{$class}] varies by [market], which does not allow implicit writes");
})->with('storages')->with(['assignment', 'constructor', 'fill']);

it('names the dimension a partial at() leaves out', function (string $class): void {
    (new $class)->at(locale: 'de')->bottle_name = 'Saperawi DE';
})->with('storages')->throws(ImplicitWriteNotAllowedException::class, 'varies by [market]');

it('writes explicitly at the given values', function (string $class): void {
    $wine = new $class;
    $wine->at(market: 'germany')->volume = 750;
    $wine->at(market: 'eu', locale: 'en')->bottle_name = 'Saperavi EU';
    $wine->setDimensionalValue('volume', ['market' => 'usa'], 700);
    $wine->setDimensionalValue('back_label', Coordinate::of(['market' => 'default', 'locale' => 'en']), 'Dry');
    $wine->save();

    expect(stored($wine))->toBe([
        'locale:en|market:default' => ['back_label' => 'Dry'],
        'locale:en|market:eu' => ['bottle_name' => 'Saperavi EU'],
        'market:germany' => ['volume' => 750],
        'market:usa' => ['volume' => 700],
    ]);
})->with('storages');

it('takes the dimensions that allow implicit writes from the context', function (string $class): void {
    $wine = new $class;
    $wine->at(market: 'germany')->bottle_name = 'Saperawi DE';
    $wine->save();

    expect(stored($wine))->toBe(['locale:de|market:germany' => ['bottle_name' => 'Saperawi DE']]);
})->with('storages');

it('writes implicitly once the dimension allows it', function (string $class): void {
    app(MarketDimension::class)->implicitWrites = true;

    $wine = new $class;
    $wine->volume = 750;
    $wine->bottle_name = 'Saperawi DE';
    $wine->save();

    expect(stored($wine))->toBe([
        'locale:de|market:germany' => ['bottle_name' => 'Saperawi DE'],
        'market:germany' => ['volume' => 750],
    ]);
})->with('storages');

it('stores values of every type', function (string $class): void {
    $wine = wine([
        'locale:de' => ['name' => 'Saperawi'],
        'locale:de|market:germany' => ['bottle_name' => 'Saperawi DE', 'back_label' => "Trocken\nRotwein"],
        'market:germany' => ['volume' => 750, 'bottle' => ['shape' => 'burgundy', 'glass' => 'green']],
    ], class: $class);

    // Databases may reorder the keys of stored JSON objects: compare by content.
    expect(stored($wine))->toEqual([
        'locale:de' => ['name' => 'Saperawi'],
        'locale:de|market:germany' => ['bottle_name' => 'Saperawi DE', 'back_label' => "Trocken\nRotwein"],
        'market:germany' => ['volume' => 750, 'bottle' => ['glass' => 'green', 'shape' => 'burgundy']],
    ]);
})->with('storages');

it('updates stored values', function (string $class): void {
    $wine = reload(wine(['locale:de|market:germany' => ['bottle_name' => 'Saperawi', 'back_label' => 'Trocken']], class: $class));

    $wine->at(market: 'germany')->bottle_name = 'Saperawi 2020';
    $wine->save();

    expect(stored($wine))->toBe(['locale:de|market:germany' => ['bottle_name' => 'Saperawi 2020', 'back_label' => 'Trocken']]);
})->with('storages');

it('removes values with null', function (string $class): void {
    $wine = reload(wine([
        'locale:de|market:germany' => ['bottle_name' => 'Saperawi', 'back_label' => 'Trocken'],
        'market:germany' => ['volume' => 750],
    ], class: $class));

    $wine->at(market: 'germany')->bottle_name = null;
    $wine->forgetDimensionalValue('volume', ['market' => 'germany']);
    $wine->save();

    expect(stored($wine))->toBe(['locale:de|market:germany' => ['back_label' => 'Trocken']])
        ->and(reload($wine)->volume)->toBeNull();
})->with('storages');

it('keeps other models\' values apart', function (string $class): void {
    $saperavi = wine(['locale:de' => ['name' => 'Saperawi']], class: $class);
    $rkatsiteli = wine(['locale:de' => ['name' => 'Rkaziteli']], class: $class);

    $saperavi->name = null;
    $saperavi->save();

    expect(stored($saperavi))->toBe([])
        ->and(stored($rkatsiteli))->toBe(['locale:de' => ['name' => 'Rkaziteli']]);
})->with('storages');

it('fills values by coordinate key', function (string $class): void {
    $wine = (new $class)->fillDimensionalValues([
        'locale:ka' => ['name' => 'საფერავი'],
        'locale:en|market:usa' => ['bottle_name' => 'Saperavi'],
    ]);

    expect($wine->getDirtyDimensionalValues())->toBe([
        'locale:en|market:usa' => ['bottle_name' => 'Saperavi'],
        'locale:ka' => ['name' => 'საფერავი'],
    ]);
})->with('storages');

it('checks every filled value before changing anything', function (string $class, array $values, string $exception, string $message): void {
    $wine = new $class;

    expect(fn () => $wine->fillDimensionalValues(['locale:de' => ['name' => 'Saperawi'], ...$values]))->toThrow($exception, $message)
        ->and($wine->getDirtyDimensionalValues())->toBe([]);
})->with('storages')->with([
    'missing dimension' => [['locale:de' => ['name' => 'Saperawi', 'bottle_name' => 'x']], InvalidCoordinateException::class, 'Attribute [bottle_name] of ['],
    'extra dimension' => [['locale:de|market:eu' => ['name' => 'x']], InvalidCoordinateException::class, 'cannot be stored at [locale:de|market:eu]'],
    'unsorted key' => [['market:eu|locale:de' => ['bottle_name' => 'x']], InvalidCoordinateException::class, 'dimensions must be sorted by key'],
    'unknown value' => [['market:mars' => ['volume' => 1]], InvalidCoordinateException::class, 'Dimension [market] has no value [mars]'],
    'plain attribute' => [['locale:de' => ['abv' => 1]], AttributeNotDimensionalException::class, 'Attribute [abv]'],
    'not an array' => [['locale:de' => 'Saperawi'], InvalidArgumentException::class, 'Values at [locale:de] must be an array'],
]);

it('fills several attributes at one coordinate through at()', function (string $class): void {
    $wine = new $class;
    $wine->at(market: 'germany')->fill(['bottle_name' => 'Saperawi DE', 'volume' => 750]);

    expect($wine->getDirtyDimensionalValues())->toBe([
        'locale:de|market:germany' => ['bottle_name' => 'Saperawi DE'],
        'market:germany' => ['volume' => 750],
    ]);
})->with('storages');

it('checks every value filled through at() before changing anything', function (string $class): void {
    $wine = new $class;

    expect(fn () => $wine->at(locale: 'de')->fill(['name' => 'Saperawi', 'volume' => 750]))->toThrow(ImplicitWriteNotAllowedException::class)
        ->and($wine->getDirtyDimensionalValues())->toBe([]);
})->with('storages');

it('forgets through at()', function (string $class): void {
    $wine = reload(wine(['market:germany' => ['volume' => 750]], class: $class));

    $wine->at(market: 'germany')->forget('volume')->save();

    expect(stored($wine))->toBe([]);
})->with('storages');

it('passes plain attributes written through at() to the model', function (string $class): void {
    $wine = new $class;
    $wine->at(market: 'germany')->abv = 13.5;

    expect($wine->abv)->toBe(13.5);
})->with('storages');

it('keeps a write equal to the stored value out of the changes', function (string $class): void {
    $wine = reload(wine(['market:germany' => ['volume' => 750]], class: $class));

    $wine->at(market: 'germany')->volume = 750;

    expect($wine->getDirtyDimensionalValues())->toBe([])
        ->and($wine->isDirty())->toBeFalse();
})->with('storages');
