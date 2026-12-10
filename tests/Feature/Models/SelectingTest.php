<?php

declare(strict_types=1);

use Tipi\ContentDimensions\Exceptions\AttributeNotDimensionalException;

beforeEach(function (): void {
    useMarket('germany');
    useLocale('de');
});

/**
 * Two wines of the storage, their keys in $test->saperavi and ->mtsvane.
 */
function seedSelectWines(string $class): void
{
    $test = test();

    $test->saperavi = wine([
        'locale:en|market:default' => ['bottle_name' => 'Saperavi'],
        'locale:de|market:eu' => ['bottle_name' => 'Saperawi EU'],
        'market:europe' => ['volume' => 700, 'bottle' => ['shape' => 'burgundy']],
        'market:usa' => ['volume' => 750],
    ], ['abv' => 13.5], $class)->getKey();

    $test->mtsvane = wine(['market:usa' => ['volume' => 9]], ['abv' => 11.0], $class)->getKey();
}

it('selects values typed like reads', function (string $class): void {
    seedSelectWines($class);

    $wines = $class::selectDimensional('volume', 'shown_volume')
        ->selectDimensional('bottle', 'shown_bottle')
        ->selectDimensional('bottle_name', 'label')
        ->orderBy('id')
        ->get();

    expect($wines->pluck('shown_volume')->all())->toBe([700, null])
        ->and($wines->pluck('shown_bottle')->all())->toBe([['shape' => 'burgundy'], null])
        ->and($wines->pluck('label')->all())->toBe(['Saperawi EU', null])
        ->and((float) $wines->first()->abv)->toBe(13.5);
})->with('storages');

it('selects what a read shows', function (string $class): void {
    seedSelectWines($class);

    foreach ($class::selectDimensional('bottle_name', 'label')->selectDimensional('volume', 'shown_volume')->get() as $wine) {
        expect($wine->label)->toBe($wine->bottle_name)
            ->and($wine->shown_volume)->toBe($wine->volume);
    }
})->with('storages');

it('selects at given values, or exactly', function (string $class): void {
    seedSelectWines($class);

    $wines = $class::selectDimensional('volume', 'us_volume', ['market' => 'usa'])
        ->selectDimensional('bottle_name', 'german_label', fallback: false)
        ->selectDimensional('bottle_name', 'eu_label', ['market' => 'eu'], fallback: false)
        ->orderBy('id')
        ->get();

    expect($wines->pluck('us_volume')->all())->toBe([750, 9])
        ->and($wines->pluck('german_label')->all())->toBe([null, null])
        ->and($wines->pluck('eu_label')->all())->toBe(['Saperawi EU', null]);
})->with('storages');

it('keeps an existing select', function (string $class): void {
    seedSelectWines($class);

    $wine = $class::select('id')->selectDimensional('volume', 'shown_volume')->orderBy('id')->first();

    expect(array_keys($wine->getAttributes()))->toBe(['id', 'shown_volume'])
        ->and($wine->shown_volume)->toBe(700);
})->with('storages');

it('leaves the models clean', function (string $class): void {
    seedSelectWines($class);

    $wine = $class::selectDimensional('volume', 'shown_volume')->orderBy('id')->first();

    expect($wine->isDirty())->toBeFalse()
        ->and($wine->getDirty())->toBe([])
        ->and($wine->save())->toBeTrue()
        ->and(stored($wine))->toHaveKey('market:europe');
})->with('storages');

it('serializes the selected values', function (string $class): void {
    seedSelectWines($class);

    expect($class::selectDimensional('volume', 'shown_volume')->orderBy('id')->first()->toArray())
        ->toMatchArray(['shown_volume' => 700, 'volume' => 700]);
})->with('storages');

it('types selected values on every way of fetching models', function (string $class): void {
    seedSelectWines($class);

    $query = fn () => $class::selectDimensional('volume', 'shown_volume')->orderBy('id');

    expect($query()->first()->shown_volume)->toBe(700)
        ->and($query()->paginate(1)->first()->shown_volume)->toBe(700)
        ->and($query()->cursor()->first()->shown_volume)->toBe(700)
        ->and($query()->lazy(1)->first()->shown_volume)->toBe(700)
        ->and($query()->find($this->mtsvane)->shown_volume)->toBeNull();
})->with('storages');

it('selects with filters and ordering in one query', function (string $class): void {
    seedSelectWines($class);

    $queries = countQueries(function () use ($class): void {
        $wines = $class::selectDimensional('volume', 'us_volume', ['market' => 'usa'])
            ->whereDimensionalIn('volume', [750, 9], ['market' => 'usa'])
            ->orderByDimensional('volume', 'desc', ['market' => 'usa'])
            ->get();

        expect($wines->pluck('us_volume')->all())->toBe([750, 9]);
    });

    expect($queries)->toBe(1);
})->with('storages');

it('rejects aliases that would hide or break a value', function (string $class, string $as, string $message): void {
    expect(fn () => $class::selectDimensional('volume', $as))->toThrow(InvalidArgumentException::class, $message);
})->with('storages')->with([
    'a dimensional attribute' => ['bottle_name', '[bottle_name] is a dimensional attribute'],
    'itself' => ['volume', '[volume] is a dimensional attribute'],
    'not an identifier' => ['shown volume', '[shown volume] is not a valid column alias'],
    'SQL' => ['x; drop table wines', 'is not a valid column alias'],
]);

it('rejects plain attributes', function (string $class): void {
    $class::selectDimensional('abv', 'shown_abv');
})->with('storages')->throws(AttributeNotDimensionalException::class);
