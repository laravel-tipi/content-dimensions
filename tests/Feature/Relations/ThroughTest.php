<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Tipi\ContentDimensions\Tests\Fixtures\Models\BaseWine;

/*
 | BaseWine::bottlings() reaches bottlings through batches, the coordinate
 | on bottlings; batchBottlings() the same with the coordinate on batches;
 | firstBottling() is the has-one-through counterpart of bottlings().
 */

/**
 * Batches of the wine, each at a coordinate (or none), with bottlings at
 * coordinates.
 *
 * @param  list<array{batch: ?string, bottlings: array<string, ?string>}>  $batches  bottling label => coordinate
 */
function bottle(BaseWine $wine, array $batches): void
{
    foreach ($batches as $batch) {
        $id = DB::table('batches')->insertGetId(['wine_id' => $wine->getKey(), 'coordinate' => $batch['batch']]);

        foreach ($batch['bottlings'] as $label => $coordinate) {
            DB::table('bottlings')->insert(['batch_id' => $id, 'coordinate' => $coordinate, 'label' => $label]);
        }
    }
}

it('reads the far rows at the first market of the chain that has any', function (string $class): void {
    $wine = wine(class: $class);
    bottle($wine, [
        ['batch' => null, 'bottlings' => ['a default' => 'market:default', 'b eu' => 'market:eu']],
        ['batch' => null, 'bottlings' => ['c eu' => 'market:eu', 'd usa' => 'market:usa']],
    ]);

    useMarket('germany');
    $loaded = reload($wine);

    expect($loaded->bottlings->pluck('label')->all())->toBe(['b eu', 'c eu'])
        ->and($loaded->firstBottling->label)->toBe('b eu')
        ->and(dimensions()->within(['market' => 'russia'], static fn () => $loaded->bottlings->pluck('label')->all()))->toBe(['a default']);
})->with('storages');

it('reads through the intermediate rows at the first market that has any', function (string $class): void {
    $wine = wine(class: $class);
    bottle($wine, [
        ['batch' => 'market:default', 'bottlings' => ['a' => null, 'b' => null]],
        ['batch' => 'market:europe', 'bottlings' => ['c' => null]],
    ]);

    useMarket('germany');
    expect(reload($wine)->batchBottlings->pluck('label')->all())->toBe(['c']);

    useMarket('usa');
    expect(reload($wine)->batchBottlings->pluck('label')->all())->toBe(['a', 'b']);
})->with('storages');

it('eager loads and counts with fallback', function (string $class): void {
    $first = wine(class: $class);
    $second = wine(class: $class);
    bottle($first, [['batch' => null, 'bottlings' => ['a' => 'market:default', 'b' => 'market:germany', 'c' => 'market:germany']]]);
    bottle($second, [['batch' => null, 'bottlings' => ['d' => 'market:default']]]);

    useMarket('germany');
    $key = (new $class)->getKeyName();
    $wines = $class::query()->with('bottlings')->withCount('bottlings')->orderBy($key)->get();

    expect($wines->map(static fn (BaseWine $wine): array => $wine->bottlings->pluck('label')->all())->all())->toBe([['b', 'c'], ['d']])
        ->and($wines->pluck('bottlings_count')->map(intval(...))->all())->toBe([2, 1]);
})->with('storages');
