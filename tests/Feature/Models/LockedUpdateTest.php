<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Tipi\ContentDimensions\Tests\Fixtures\Models\Wine;

beforeEach(function (): void {
    useMarket('germany');
    useLocale('de');
});

it('reads what is stored, then saves what the callback changed', function (): void {
    $wine = reload(wine(['market:germany' => ['volume' => 700]]));
    $wine->volume;

    DB::table('wine_dimensional_values')->update(['volume' => 720]);

    $result = $wine->lockDimensionalValuesForUpdate(function (Wine $wine): string {
        $wine->at(market: 'germany')->volume += 30;

        return 'done';
    });

    expect($result)->toBe('done')
        ->and(rows())->toBe(['market:germany' => ['volume' => 750]])
        ->and($wine->isDirty())->toBeFalse();
});

it('discards the changes of a callback that throws', function (): void {
    $wine = reload(wine(['market:germany' => ['volume' => 700]]));

    expect(fn () => $wine->lockDimensionalValuesForUpdate(function (Wine $wine): void {
        $wine->at(market: 'germany')->volume = 750;

        throw new RuntimeException('stale');
    }))->toThrow(RuntimeException::class, 'stale')
        ->and($wine->getDirtyDimensionalValues())->toBe([])
        ->and(rows())->toBe(['market:germany' => ['volume' => 700]]);
});

it('requires a saved model', function (): void {
    (new Wine)->lockDimensionalValuesForUpdate(fn () => null);
})->throws(LogicException::class, 'not saved yet');

it('requires no unsaved values', function (): void {
    $wine = wine();
    $wine->name = 'Saperawi';

    $wine->lockDimensionalValuesForUpdate(fn () => null);
})->throws(LogicException::class, 'Save or discard the unsaved dimensional values');

it('fails for a deleted model', function (): void {
    $wine = wine();
    DB::table('wines')->delete();

    $wine->lockDimensionalValuesForUpdate(fn () => null);
})->throws(ModelNotFoundException::class);
