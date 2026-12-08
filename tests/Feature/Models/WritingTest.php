<?php

declare(strict_types=1);

use Tipi\ContentDimensions\Coordinate;
use Tipi\ContentDimensions\Exceptions\AttributeNotDimensionalException;
use Tipi\ContentDimensions\Exceptions\ImplicitWriteNotAllowedException;
use Tipi\ContentDimensions\Exceptions\InvalidCoordinateException;
use Tipi\ContentDimensions\Exceptions\InvalidDimensionalModelException;
use Tipi\ContentDimensions\Tests\Fixtures\Dimensions\MarketDimension;
use Tipi\ContentDimensions\Tests\Fixtures\Models\ElsewhereWine;
use Tipi\ContentDimensions\Tests\Fixtures\Models\OrphanWine;
use Tipi\ContentDimensions\Tests\Fixtures\Models\Wine;

beforeEach(function (): void {
    useMarket('germany');
    useLocale('de');
});

it('writes implicitly when every dimension allows it', function (): void {
    $wine = new Wine;
    $wine->name = 'Saperawi';
    $wine->save();

    expect(rows())->toBe(['locale:de' => ['name' => 'Saperawi']])
        ->and(reload($wine)->name)->toBe('Saperawi');
});

it('refuses implicit writes of attributes with a dimension that forbids them', function (string $how): void {
    $write = match ($how) {
        'assignment' => function (): void {
            $wine = new Wine;
            $wine->volume = 750;
        },
        'constructor' => fn () => new Wine(['volume' => 750]),
        'fill' => fn () => (new Wine)->fill(['volume' => 750]),
    };

    expect($write)->toThrow(ImplicitWriteNotAllowedException::class, 'Attribute [volume] of ['.Wine::class.'] varies by [market], which does not allow implicit writes');
})->with(['assignment', 'constructor', 'fill']);

it('names the dimension a partial at() leaves out', function (): void {
    (new Wine)->at(locale: 'de')->bottle_name = 'Saperawi DE';
})->throws(ImplicitWriteNotAllowedException::class, 'varies by [market]');

it('writes explicitly at the given values', function (): void {
    $wine = new Wine;
    $wine->at(market: 'germany')->volume = 750;
    $wine->at(market: 'eu', locale: 'en')->bottle_name = 'Saperavi EU';
    $wine->setDimensionalValue('volume', ['market' => 'usa'], 700);
    $wine->setDimensionalValue('back_label', Coordinate::of(['market' => 'default', 'locale' => 'en']), 'Dry');
    $wine->save();

    expect(rows())->toBe([
        'locale:en|market:default' => ['back_label' => 'Dry'],
        'locale:en|market:eu' => ['bottle_name' => 'Saperavi EU'],
        'market:germany' => ['volume' => 750],
        'market:usa' => ['volume' => 700],
    ]);
});

it('takes the dimensions that allow implicit writes from the context', function (): void {
    $wine = new Wine;
    $wine->at(market: 'germany')->bottle_name = 'Saperawi DE';
    $wine->save();

    expect(rows())->toBe(['locale:de|market:germany' => ['bottle_name' => 'Saperawi DE']]);
});

it('writes implicitly once the dimension allows it', function (): void {
    app(MarketDimension::class)->implicitWrites = true;

    $wine = new Wine;
    $wine->volume = 750;
    $wine->bottle_name = 'Saperawi DE';
    $wine->save();

    expect(rows())->toBe([
        'locale:de|market:germany' => ['bottle_name' => 'Saperawi DE'],
        'market:germany' => ['volume' => 750],
    ]);
});

it('keeps attributes of different dimensions on separate rows', function (): void {
    wine([
        'locale:de' => ['name' => 'Saperawi'],
        'locale:de|market:germany' => ['bottle_name' => 'Saperawi DE', 'back_label' => 'Trocken'],
        'market:germany' => ['volume' => 750, 'bottle' => ['shape' => 'burgundy']],
    ]);

    expect(rows())->toBe([
        'locale:de' => ['name' => 'Saperawi'],
        'locale:de|market:germany' => ['bottle_name' => 'Saperawi DE', 'back_label' => 'Trocken'],
        'market:germany' => ['volume' => 750, 'bottle' => '{"shape":"burgundy"}'],
    ]);
});

it('updates stored values', function (): void {
    $wine = reload(wine(['locale:de|market:germany' => ['bottle_name' => 'Saperawi', 'back_label' => 'Trocken']]));

    $wine->at(market: 'germany')->bottle_name = 'Saperawi 2020';
    $wine->save();

    expect(rows())->toBe(['locale:de|market:germany' => ['bottle_name' => 'Saperawi 2020', 'back_label' => 'Trocken']]);
});

it('removes values with null, and rows left empty', function (): void {
    $wine = reload(wine([
        'locale:de|market:germany' => ['bottle_name' => 'Saperawi', 'back_label' => 'Trocken'],
        'market:germany' => ['volume' => 750],
    ]));

    $wine->at(market: 'germany')->bottle_name = null;
    $wine->forgetDimensionalValue('volume', ['market' => 'germany']);
    $wine->save();

    expect(rows())->toBe(['locale:de|market:germany' => ['back_label' => 'Trocken']])
        ->and(reload($wine)->volume)->toBeNull();
});

it('fills values by coordinate key', function (): void {
    $wine = (new Wine)->fillDimensionalValues([
        'locale:ka' => ['name' => 'საფერავი'],
        'locale:en|market:usa' => ['bottle_name' => 'Saperavi'],
    ]);

    expect($wine->getDirtyDimensionalValues())->toBe([
        'locale:en|market:usa' => ['bottle_name' => 'Saperavi'],
        'locale:ka' => ['name' => 'საფერავი'],
    ]);
});

it('checks every filled value before changing anything', function (array $values, string $exception, string $message): void {
    $wine = new Wine;

    expect(fn () => $wine->fillDimensionalValues(['locale:de' => ['name' => 'Saperawi'], ...$values]))->toThrow($exception, $message)
        ->and($wine->getDirtyDimensionalValues())->toBe([]);
})->with([
    'missing dimension' => [['locale:de' => ['name' => 'Saperawi', 'bottle_name' => 'x']], InvalidCoordinateException::class, 'Attribute [bottle_name] of ['.Wine::class.'] varies by [market, locale], so it cannot be stored at [locale:de]'],
    'extra dimension' => [['locale:de|market:eu' => ['name' => 'x']], InvalidCoordinateException::class, 'cannot be stored at [locale:de|market:eu]'],
    'unsorted key' => [['market:eu|locale:de' => ['bottle_name' => 'x']], InvalidCoordinateException::class, 'dimensions must be sorted by key'],
    'unknown value' => [['market:mars' => ['volume' => 1]], InvalidCoordinateException::class, 'Dimension [market] has no value [mars]'],
    'plain attribute' => [['locale:de' => ['abv' => 1]], AttributeNotDimensionalException::class, 'Attribute [abv]'],
    'not an array' => [['locale:de' => 'Saperawi'], InvalidArgumentException::class, 'Values at [locale:de] must be an array'],
]);

it('fills several attributes at one coordinate through at()', function (): void {
    $wine = new Wine;
    $wine->at(market: 'germany')->fill(['bottle_name' => 'Saperawi DE', 'volume' => 750]);

    expect($wine->getDirtyDimensionalValues())->toBe([
        'locale:de|market:germany' => ['bottle_name' => 'Saperawi DE'],
        'market:germany' => ['volume' => 750],
    ]);
});

it('checks every value filled through at() before changing anything', function (): void {
    $wine = new Wine;

    expect(fn () => $wine->at(locale: 'de')->fill(['name' => 'Saperawi', 'volume' => 750]))->toThrow(ImplicitWriteNotAllowedException::class)
        ->and($wine->getDirtyDimensionalValues())->toBe([]);
});

it('forgets through at()', function (): void {
    $wine = reload(wine(['market:germany' => ['volume' => 750]]));

    $wine->at(market: 'germany')->forget('volume')->save();

    expect(rows())->toBe([]);
});

it('passes plain attributes written through at() to the model', function (): void {
    $wine = new Wine;
    $wine->at(market: 'germany')->abv = 13.5;

    expect($wine->abv)->toBe(13.5);
});

it('keeps a write equal to the stored value out of the changes', function (): void {
    $wine = reload(wine(['market:germany' => ['volume' => 750]]));

    $wine->at(market: 'germany')->volume = 750;

    expect($wine->getDirtyDimensionalValues())->toBe([])
        ->and($wine->isDirty())->toBeFalse();
});

it('requires the row model', function (): void {
    (new OrphanWine)->dimensionalValues();
})->throws(InvalidDimensionalModelException::class, 'OrphanWineDimensionalValue] does not exist');

it('requires the rows on the model connection', function (): void {
    $wine = new ElsewhereWine;
    $wine->name = 'Saperawi';
    $wine->save();
})->throws(InvalidDimensionalModelException::class, 'is on the [testing] connection, but its dimensional value rows');
