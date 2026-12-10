<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;
use Tipi\ContentDimensions\Exceptions\AttributeNotDimensionalException;
use Tipi\ContentDimensions\Exceptions\DimensionNotFoundException;
use Tipi\ContentDimensions\Exceptions\InvalidCoordinateException;
use Tipi\ContentDimensions\Tests\Fixtures\Enums\Shape;
use Tipi\ContentDimensions\Tests\Fixtures\Models\BaseWine;
use Tipi\ContentDimensions\Tests\TestCase;

/*
 | Values mostly live high in the market tree, as in an application:
 | defaults for everyone, a few overrides for EU and Germany.
 */
beforeEach(function (): void {
    useMarket('germany');
    useLocale('de');
});

/**
 * Three wines of the storage, their keys in $test->saperavi, ->rkatsiteli
 * and ->mtsvane.
 */
function seedQueryWines(string $class): void
{
    $test = test();

    $test->saperavi = wine([
        'locale:de' => ['name' => 'Saperawi'],
        'locale:en' => ['name' => 'Saperavi'],
        'locale:en|market:default' => ['bottle_name' => 'Saperavi'],
        'locale:de|market:eu' => ['bottle_name' => 'Saperawi EU'],
        'market:default' => ['volume' => 750],
        'market:europe' => ['volume' => 700],
    ], ['abv' => 13.5], $class)->getKey();

    $test->rkatsiteli = wine([
        'locale:en' => ['name' => 'Rkatsiteli'],
        'locale:en|market:default' => ['bottle_name' => 'Rkatsiteli'],
        'locale:de|market:germany' => ['bottle_name' => 'Rkaziteli DE'],
        'market:default' => ['volume' => 1000],
        'market:germany' => ['volume' => 500],
    ], ['abv' => 12.0], $class)->getKey();

    $test->mtsvane = wine([
        'locale:ka' => ['name' => 'მწვანე'],
        'market:usa' => ['volume' => 9],
    ], ['abv' => 11.0], $class)->getKey();
}

/**
 * @param  Builder<covariant BaseWine>  $query
 * @return list<int>
 */
function ids($query): array
{
    return $query->orderBy('id')->pluck('id')->map(fn ($id): int => (int) $id)->all();
}

it('matches what a read shows, by default', function (string $class): void {
    seedQueryWines($class);

    expect(ids($class::whereDimensional('volume', '=', 700)))->toBe([$this->saperavi])
        ->and(ids($class::whereDimensional('volume', '=', 500)))->toBe([$this->rkatsiteli])
        ->and(ids($class::whereDimensional('bottle_name', '=', 'Saperawi EU')))->toBe([$this->saperavi])
        ->and(ids($class::whereDimensional('name', '=', 'Rkatsiteli')))->toBe([$this->rkatsiteli]);
})->with('storages');

it('agrees with reads for every attribute, wine and context', function (string $class, array $context): void {
    seedQueryWines($class);

    dimensions()->within($context, function () use ($class): void {
        foreach ($class::all() as $wine) {
            foreach (['name', 'bottle_name', 'volume'] as $attribute) {
                $value = $wine->{$attribute};
                $query = $value === null
                    ? $class::whereDimensional($attribute, '=', null)
                    : $class::whereDimensional($attribute, '=', $value);

                expect($query->whereKey($wine->getKey())->exists())->toBeTrue("{$attribute} of wine {$wine->getKey()}")
                    ->and($class::whereKey($wine->getKey())->pluckDimensional($attribute)->first())->toBe($value);
            }
        }
    });
})->with('storages')->with([
    'germany, de' => [['market' => 'germany', 'locale' => 'de']],
    'eu, de' => [['market' => 'eu', 'locale' => 'de']],
    'usa, en' => [['market' => 'usa', 'locale' => 'en']],
    'russia, ka' => [['market' => 'russia', 'locale' => 'ka']],
    'default, en' => [['market' => 'default', 'locale' => 'en']],
]);

it('matches only exactly stored values without fallback', function (string $class): void {
    seedQueryWines($class);

    expect(ids($class::whereDimensional('volume', '=', 700, fallback: false)))->toBe([])
        ->and(ids($class::whereDimensional('volume', '=', 500, fallback: false)))->toBe([$this->rkatsiteli])
        ->and(ids($class::whereDimensional('volume', '=', 700, ['market' => 'europe'], fallback: false)))->toBe([$this->saperavi]);
})->with('storages');

it('queries at given values, the context filling the rest', function (string $class): void {
    seedQueryWines($class);

    expect(ids($class::whereDimensional('volume', '=', 750, ['market' => 'usa'])))->toBe([$this->saperavi])
        ->and(ids($class::whereDimensional('bottle_name', '=', 'Rkatsiteli', ['market' => 'usa', 'locale' => 'en'])))->toBe([$this->rkatsiteli])
        ->and(ids($class::whereDimensional('bottle_name', '=', 'Saperawi EU', ['market' => 'eu'])))->toBe([$this->saperavi])
        ->and(ids($class::whereDimensional('name', '=', 'Saperawi', ['market' => 'usa'])))->toBe([$this->saperavi]);
})->with('storages');

it('binds the candidates when the scope is called', function (string $class): void {
    seedQueryWines($class);

    $query = dimensions()->within(['market' => 'usa'], fn () => $class::whereDimensional('volume', '=', 9));

    expect(ids($query))->toBe([$this->mtsvane]);
})->with('storages');

it('tests for missing and present values with null', function (string $class): void {
    seedQueryWines($class);

    expect(ids($class::whereDimensional('volume', '=', null)))->toBe([$this->mtsvane])
        ->and(ids($class::whereDimensional('volume', '!=', null)))->toBe([$this->saperavi, $this->rkatsiteli])
        ->and(ids($class::whereDimensional('name', '<>', null, fallback: false)))->toBe([$this->saperavi]);
})->with('storages');

it('finds stored and missing values exactly', function (string $class): void {
    seedQueryWines($class);

    expect(ids($class::whereHasDimensionalValue('volume')))->toBe([$this->rkatsiteli])
        ->and(ids($class::whereHasDimensionalValue('volume', ['market' => 'default'])))->toBe([$this->saperavi, $this->rkatsiteli])
        ->and(ids($class::whereDoesntHaveDimensionalValue('volume', ['market' => 'europe'])))->toBe([$this->rkatsiteli, $this->mtsvane])
        ->and(ids($class::whereDoesntHaveDimensionalValue('bottle_name', ['market' => 'eu'])))->toBe([$this->rkatsiteli, $this->mtsvane]);
})->with('storages');

it('combines with other conditions', function (string $class): void {
    seedQueryWines($class);

    expect(ids($class::where('abv', '>', 13)->orWhereDimensional('volume', '=', 500)))->toBe([$this->saperavi, $this->rkatsiteli])
        ->and(ids($class::where('abv', '<', 13)->whereDimensional('volume', '!=', null)))->toBe([$this->rkatsiteli])
        ->and(ids($class::where(fn ($query) => $query->whereDimensional('volume', '=', 700)->orWhereDimensional('volume', '=', 500))))->toBe([$this->saperavi, $this->rkatsiteli]);
})->with('storages');

it('compares numbers numerically', function (string $class): void {
    seedQueryWines($class);

    expect(ids($class::whereDimensional('volume', '>', 600, ['market' => 'usa'])))->toBe([$this->saperavi, $this->rkatsiteli])
        ->and(ids($class::whereDimensional('volume', '<', 10, ['market' => 'usa'])))->toBe([$this->mtsvane])
        ->and(ids($class::whereDimensional('volume', '>=', '700')))->toBe([$this->saperavi]);
})->with('storages');

it('searches with like', function (string $class): void {
    seedQueryWines($class);

    expect(ids($class::whereDimensional('bottle_name', 'like', '%EU')))->toBe([$this->saperavi])
        ->and(ids($class::whereDimensional('bottle_name', 'not like', '%EU')))->toBe([$this->rkatsiteli]);
})->with('storages');

it('searches case-insensitively with ilike on PostgreSQL, and rejects it elsewhere', function (string $class): void {
    seedQueryWines($class);

    if (TestCase::databaseDriver() === 'pgsql') {
        expect(ids($class::whereDimensional('bottle_name', 'ilike', '%saperawi%')))->toBe([$this->saperavi])
            ->and(ids($class::whereDimensional('bottle_name', 'not ilike', '%saperawi%')))->toBe([$this->rkatsiteli]);
    } else {
        expect(fn () => $class::whereDimensional('bottle_name', 'ilike', '%sap%'))
            ->toThrow(InvalidArgumentException::class, 'Operator [ilike] is only supported on PostgreSQL.');
    }
})->with('storages');

it('compares backed enums by value and Stringable objects as strings', function (string $class): void {
    seedQueryWines($class);

    $saperavi = $class::query()->findOrFail($this->saperavi);
    $saperavi->at(market: 'eu')->bottle_name = 'Burgundy';
    $saperavi->save();

    expect(ids($class::whereDimensional('bottle_name', '=', Shape::Burgundy)))->toBe([$this->saperavi])
        ->and(ids($class::whereDimensional('bottle_name', '=', Str::of('Burgundy'))))->toBe([$this->saperavi]);
})->with('storages');

it('rejects unsupported operators and operands', function (string $class, string $operator, mixed $value, string $message): void {
    seedQueryWines($class);

    expect(fn () => $class::whereDimensional('volume', $operator, $value))->toThrow(InvalidArgumentException::class, $message);
})->with('storages')->with([
    'operator' => ['between', 1, 'Unsupported dimensional query operator [between]'],
    'null with <' => ['<', null, 'Operator [<] cannot be compared with null'],
    'boolean' => ['=', true, 'can be compared with strings and finite numbers, [bool] given'],
    'array' => ['=', [1], '[array] given'],
    'infinite' => ['=', INF, '[float] given'],
    'like with a number' => ['like', 7, 'Operator [like] needs a string'],
]);

it('validates the given values', function (string $class, array $at, string $exception): void {
    seedQueryWines($class);

    expect(fn () => $class::whereDimensional('volume', '=', 1, $at))->toThrow($exception);
})->with('storages')->with([
    'unknown value' => [['market' => 'mars'], InvalidCoordinateException::class],
    'unknown dimension' => [['channel' => 'web'], DimensionNotFoundException::class],
]);

it('rejects plain attributes', function (string $class): void {
    seedQueryWines($class);

    $class::whereDimensional('abv', '=', 1);
})->with('storages')->throws(AttributeNotDimensionalException::class);

it('orders by what reads show, missing values last in both directions', function (string $class): void {
    seedQueryWines($class);

    $order = fn (string $direction, array $at = [], bool $fallback = true): array => $class::orderByDimensional('volume', $direction, $at, $fallback)->orderBy('id')->pluck('id')->map(fn ($id): int => (int) $id)->all();

    expect($order('asc'))->toBe([$this->rkatsiteli, $this->saperavi, $this->mtsvane])
        ->and($order('desc'))->toBe([$this->saperavi, $this->rkatsiteli, $this->mtsvane])
        ->and($order('asc', ['market' => 'usa']))->toBe([$this->mtsvane, $this->saperavi, $this->rkatsiteli])
        ->and($order('desc', fallback: false))->toBe([$this->rkatsiteli, $this->saperavi, $this->mtsvane]);
})->with('storages');

it('orders text values', function (string $class): void {
    seedQueryWines($class);

    expect($class::orderByDimensional('bottle_name')->get()->map->bottle_name->all())->toBe(['Rkaziteli DE', 'Saperawi EU', null]);
})->with('storages');

it('rejects other order directions', function (string $class): void {
    seedQueryWines($class);

    $class::orderByDimensional('volume', 'sideways');
})->with('storages')->throws(InvalidArgumentException::class, 'Order direction must be "asc" or "desc", [sideways] given.');

it('plucks values typed like reads', function (string $class): void {
    seedQueryWines($class);

    $volumes = $class::pluckDimensional('volume');

    expect($volumes->all())->toBe([$this->saperavi => 700, $this->rkatsiteli => 500, $this->mtsvane => null])
        ->and($class::pluckDimensional('volume', fallback: false)->filter()->all())->toBe([$this->rkatsiteli => 500])
        ->and($class::where('abv', '>', 12)->pluckDimensional('bottle_name', 'abv', ['locale' => 'en', 'market' => 'usa'])->values()->all())->toBe(['Saperavi']);
})->with('storages');

it('runs one query per scope', function (string $class): void {
    seedQueryWines($class);

    expect(countQueries(fn () => $class::whereDimensional('bottle_name', 'like', '%a%')->orderByDimensional('volume')->get()))->toBe(1)
        ->and(countQueries(fn () => $class::pluckDimensional('bottle_name')))->toBe(1);
})->with('storages');

/*
 | whereDimensionalIn() and whereDimensionalNotIn()
 */

it('matches values in a list, like reads show them', function (string $class): void {
    seedQueryWines($class);

    expect(ids($class::whereDimensionalIn('volume', [700, 500])))->toBe([$this->saperavi, $this->rkatsiteli])
        ->and(ids($class::whereDimensionalIn('volume', [700])))->toBe([$this->saperavi])
        ->and(ids($class::whereDimensionalIn('bottle_name', ['Saperawi EU', 'Rkaziteli DE', 'nope'])))->toBe([$this->saperavi, $this->rkatsiteli])
        ->and(ids($class::whereDimensionalIn('volume', collect([500]))))->toBe([$this->rkatsiteli]);
})->with('storages');

it('matches values in a list exactly without fallback', function (string $class): void {
    seedQueryWines($class);

    expect(ids($class::whereDimensionalIn('volume', [700, 500], fallback: false)))->toBe([$this->rkatsiteli])
        ->and(ids($class::whereDimensionalIn('volume', [700], ['market' => 'europe'], fallback: false)))->toBe([$this->saperavi]);
})->with('storages');

it('matches values in a list at given values', function (string $class): void {
    seedQueryWines($class);

    expect(ids($class::whereDimensionalIn('volume', [750, 9], ['market' => 'usa'])))->toBe([$this->saperavi, $this->mtsvane])
        ->and(ids($class::whereDimensionalNotIn('volume', [750, 9], ['market' => 'usa'])))->toBe([$this->rkatsiteli]);
})->with('storages');

it('excludes values in a list, never matching missing values', function (string $class): void {
    seedQueryWines($class);

    // Mtsvane has no volume in Germany: it is in neither list.
    expect(ids($class::whereDimensionalNotIn('volume', [700])))->toBe([$this->rkatsiteli])
        ->and(ids($class::whereDimensionalIn('volume', [700, 500, 9])))->toBe([$this->saperavi, $this->rkatsiteli])
        ->and(ids($class::whereDimensionalNotIn('bottle_name', ['Saperawi EU'])))->toBe([$this->rkatsiteli]);
})->with('storages');

it('compares numbers in a list numerically, whatever their type', function (string $class): void {
    seedQueryWines($class);

    expect(ids($class::whereDimensionalIn('volume', ['700', 500.0])))->toBe([$this->saperavi, $this->rkatsiteli])
        ->and(ids($class::whereDimensionalNotIn('volume', ['700'])))->toBe([$this->rkatsiteli]);
})->with('storages');

it('combines lists with other conditions', function (string $class): void {
    seedQueryWines($class);

    expect(ids($class::where('abv', '>', 13)->orWhereDimensionalIn('volume', [500])))->toBe([$this->saperavi, $this->rkatsiteli])
        ->and(ids($class::where('abv', '<', 12)->orWhereDimensionalNotIn('volume', [500])))->toBe([$this->saperavi, $this->mtsvane]);
})->with('storages');

it('matches nothing in an empty list, and everything not in one', function (string $class): void {
    seedQueryWines($class);

    expect(ids($class::whereDimensionalIn('volume', [])))->toBe([])
        ->and(ids($class::whereDimensionalNotIn('volume', [])))->toBe([$this->saperavi, $this->rkatsiteli, $this->mtsvane])
        ->and(fn () => $class::whereDimensionalIn('abv', []))->toThrow(AttributeNotDimensionalException::class)
        ->and(fn () => $class::whereDimensionalIn('volume', [], ['market' => 'mars']))->toThrow(InvalidCoordinateException::class);
})->with('storages');

it('compares enums and Stringable objects in a list', function (string $class): void {
    seedQueryWines($class);

    $saperavi = $class::query()->findOrFail($this->saperavi);
    $saperavi->at(market: 'eu')->bottle_name = 'Burgundy';
    $saperavi->save();

    expect(ids($class::whereDimensionalIn('bottle_name', [Shape::Burgundy, Str::of('Rkaziteli DE')])))->toBe([$this->saperavi, $this->rkatsiteli]);
})->with('storages');

it('rejects unsupported values in a list', function (string $class, mixed $value, string $message): void {
    seedQueryWines($class);

    expect(fn () => $class::whereDimensionalIn('volume', [700, $value]))->toThrow(InvalidArgumentException::class, $message);
})->with('storages')->with([
    'null' => [null, '[null] given'],
    'boolean' => [true, '[bool] given'],
    'array' => [[1], '[array] given'],
]);
