<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\LazyLoadingViolationException;
use Tipi\ContentDimensions\Tests\Fixtures\Models\Wine;

beforeEach(function (): void {
    useMarket('germany');
    useLocale('de');

    foreach (['Saperavi', 'Rkatsiteli'] as $name) {
        wine([
            'locale:de' => ['name' => "{$name} DE"],
            'locale:ka' => ['name' => "{$name} KA"],
            'locale:en|market:default' => ['bottle_name' => $name],
            'locale:de|market:eu' => ['bottle_name' => "{$name} EU"],
            'locale:en|market:usa' => ['bottle_name' => "{$name} US"],
            'market:europe' => ['volume' => 700],
            'market:usa' => ['volume' => 750],
            'market:russia' => ['volume' => 500],
        ]);
    }
});

afterEach(function (): void {
    Model::preventLazyLoading(false);
});

/**
 * @param  Collection<int, Wine>  $wines
 * @return list<list<string>>
 */
function loadedCoordinates(Collection $wines): array
{
    return $wines->map(fn (Wine $wine): array => $wine->getRelation('dimensionalValues')->pluck('coordinate')->sort()->values()->all())->all();
}

it('loads every row with the relation', function (): void {
    $wines = Wine::with('dimensionalValues')->get();

    expect(countQueries(function () use ($wines): void {
        foreach ($wines as $wine) {
            $wine->name;
            $wine->at(market: 'usa', locale: 'en')->bottle_name;
            $wine->getDimensionalValues();
        }
    }))->toBe(0);
});

it('loads only the rows reads at the current coordinate need', function (): void {
    $queries = 0;
    $wines = null;
    $queries = countQueries(function () use (&$wines): void {
        $wines = Wine::withDimensionalValues()->get();
    });

    expect($queries)->toBe(2)
        ->and(loadedCoordinates($wines))->each->toBe(['locale:de', 'locale:de|market:eu', 'locale:en|market:default', 'market:europe'])
        ->and(countQueries(function () use ($wines): void {
            foreach ($wines as $wine) {
                expect($wine->name)->toEndWith(' DE')
                    ->and($wine->bottle_name)->toEndWith(' EU')
                    ->and($wine->volume)->toBe(700)
                    ->and($wine->back_label)->toBeNull()
                    ->and($wine->toArray())->toHaveKey('bottle_name');
            }
        }))->toBe(0);
});

it('loads every row of a model read elsewhere, lazily', function (): void {
    $wine = Wine::withDimensionalValues()->first();

    expect(countQueries(fn () => expect($wine->at(market: 'usa')->volume)->toBe(750)))->toBe(1)
        ->and($wine->getRelation('dimensionalValues'))->toHaveCount(8)
        ->and(countQueries(fn () => $wine->at(market: 'russia')->volume))->toBe(0);
});

it('loads every row for every value', function (): void {
    $wine = Wine::withDimensionalValues()->first();

    expect($wine->getDimensionalValues())->toHaveCount(8);
});

it('loads every row to compare a write elsewhere', function (): void {
    $wine = Wine::withDimensionalValues()->first();

    $wine->at(market: 'usa')->volume = 750;

    expect($wine->isDirty())->toBeFalse()
        ->and($wine->getRelation('dimensionalValues'))->toHaveCount(8);
});

it('reports the lazy load when lazy loading is prevented', function (): void {
    Model::preventLazyLoading();

    $wines = Wine::withDimensionalValues()->get();

    expect($wines->first()->bottle_name)->toEndWith(' EU')
        ->and(fn () => $wines->first()->at(market: 'usa')->volume)->toThrow(LazyLoadingViolationException::class);
});

it('loads the rows of other values too when asked', function (): void {
    Model::preventLazyLoading();

    $wines = Wine::withDimensionalValues([], ['market' => 'usa', 'locale' => 'en'])->get();

    expect(countQueries(function () use ($wines): void {
        foreach ($wines as $wine) {
            expect($wine->bottle_name)->toEndWith(' EU')
                ->and($wine->at(market: 'usa', locale: 'en')->bottle_name)->toEndWith(' US')
                ->and($wine->at(market: 'usa', locale: 'en')->volume)->toBe(750);
        }
    }))->toBe(0);
});

it('loads the rows for an enclosing within()', function (): void {
    $wines = dimensions()->within(['market' => 'russia', 'locale' => 'ka'], fn () => Wine::withDimensionalValues()->get());

    expect(loadedCoordinates($wines))->each->toBe(['locale:en|market:default', 'locale:ka', 'market:russia'])
        ->and(dimensions()->within(['market' => 'russia', 'locale' => 'ka'], fn () => $wines->first()->volume))->toBe(500);
});

it('becomes complete once the relation is replaced', function (): void {
    $wine = Wine::withDimensionalValues()->first();

    $wine->load('dimensionalValues');

    expect(countQueries(fn () => $wine->at(market: 'usa')->volume))->toBe(0);
});

it('reads correctly after a write to a partially loaded model', function (): void {
    $wine = Wine::withDimensionalValues()->first();

    $wine->name = 'Changed';
    $wine->save();

    expect($wine->name)->toBe('Changed')
        ->and($wine->at(market: 'usa')->volume)->toBe(750);
});

it('loads nothing extra for single models fetched alone', function (): void {
    $wine = reload(Wine::query()->first());

    expect(countQueries(fn () => [$wine->name, $wine->at(market: 'usa')->volume]))->toBe(1);
});
