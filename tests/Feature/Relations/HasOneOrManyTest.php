<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Tipi\ContentDimensions\Exceptions\ImplicitWriteNotAllowedException;
use Tipi\ContentDimensions\Tests\Fixtures\Models\BaseWine;

/*
 | BaseWine::prices() (hasMany), label() (hasOne), notes() (morphMany) and
 | featuredNote() (morphOne) vary by market: the related rows have a
 | coordinate column.
 */

/**
 * @param  array<string, list<int>>  $prices  market => amounts
 */
function addPrices(BaseWine $wine, array $prices): void
{
    foreach ($prices as $market => $amounts) {
        foreach ($amounts as $amount) {
            $wine->prices()->at(['market' => $market])->create(['amount' => $amount]);
        }
    }
}

it('reads the related rows at the first market of the chain that has any', function (string $class): void {
    $wine = wine(class: $class);
    addPrices($wine, ['default' => [10, 11], 'eu' => [20], 'usa' => [30]]);

    useMarket('germany');
    expect(reload($wine)->prices->pluck('amount')->all())->toBe([20]);

    useMarket('russia');
    expect(reload($wine)->prices->pluck('amount')->all())->toBe([10, 11]);
})->with('models');

it('reads one related row at the first market that has any', function (string $class): void {
    $wine = wine(class: $class);
    $wine->label()->at(['market' => 'default'])->create(['text' => 'default']);
    $wine->label()->at(['market' => 'europe'])->create(['text' => 'europe']);

    useMarket('germany');
    expect(reload($wine)->label->text)->toBe('europe');

    useMarket('usa');
    expect(reload($wine)->label->text)->toBe('default');
})->with('storages');

it('reads polymorphic related rows of the model\'s type only', function (string $class): void {
    $wine = wine(class: $class);
    $wine->notes()->at(['market' => 'default'])->create(['body' => 'b default']);
    $wine->notes()->at(['market' => 'germany'])->create(['body' => 'a german']);
    DB::table('notes')->insert(['noteable_type' => 'other', 'noteable_id' => $wine->getKey(), 'coordinate' => 'market:eu', 'body' => 'other']);

    useMarket('germany');
    $loaded = reload($wine);

    expect($loaded->notes->pluck('body')->all())->toBe(['a german'])
        ->and($loaded->featuredNote->body)->toBe('a german')
        ->and(dimensions()->within(['market' => 'eu'], static fn () => $loaded->notes->pluck('body')->all()))->toBe(['b default']);
})->with('storages');

it('eager loads every model in one query', function (string $class): void {
    $first = wine(class: $class);
    $second = wine(class: $class);
    addPrices($first, ['default' => [10], 'germany' => [40, 41]]);
    addPrices($second, ['default' => [12]]);

    useMarket('germany');

    $queries = countQueries(function () use ($class, &$wines): void {
        $wines = $class::query()->with('prices')->orderBy((new $class)->getKeyName())->get();
        $wines->each(static fn (BaseWine $wine) => $wine->prices);
    });

    expect($queries)->toBe(2)
        ->and($wines->map(static fn (BaseWine $wine): array => $wine->prices->pluck('amount')->all())->all())->toBe([[40, 41], [12]]);
})->with('storages');

it('queries existence and counts with fallback', function (string $class): void {
    $german = wine(class: $class);
    $default = wine(class: $class);
    $none = wine(class: $class);
    addPrices($german, ['default' => [1], 'germany' => [2, 3]]);
    addPrices($default, ['default' => [1]]);
    addPrices($none, ['usa' => [1]]);

    useMarket('germany');
    $key = (new $class)->getKeyName();

    expect($class::query()->withCount('prices')->orderBy($key)->pluck('prices_count')->map(intval(...))->all())->toBe([2, 1, 0])
        ->and($class::query()->whereHas('prices', static fn ($query) => $query->where('amount', 1))->pluck($key)->all())->toEqual([$default->getKey()]);
})->with('storages');

it('creates related models at the write market', function (string $class): void {
    $wine = wine(class: $class);

    expect(fn () => $wine->prices()->create(['amount' => 1]))->toThrow(ImplicitWriteNotAllowedException::class);

    $wine->prices()->at(['market' => 'usa'])->create(['amount' => 1]);
    $wine->prices()->at(['market' => 'usa'])->saveMany([new ($wine->prices()->getRelated()::class)(['amount' => 2])]);
    $wine->prices()->at(['market' => 'usa'])->forceCreate(['amount' => 3]);
    $wine->notes()->at(['market' => 'usa'])->create(['body' => 'usa']);

    expect(DB::table('prices')->pluck('coordinate')->unique()->all())->toBe(['market:usa'])
        ->and(DB::table('notes')->value('coordinate'))->toBe('market:usa');
})->with('storages');
