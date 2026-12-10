<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\ModelNotFoundException;

beforeEach(function (): void {
    useMarket('germany');
    useLocale('de');
});

it('reads what is stored, then saves what the callback changed', function (string $class): void {
    $wine = reload(wine(['market:germany' => ['volume' => 700]], class: $class));
    $wine->volume;

    // Another process writes after this copy was loaded.
    $elsewhere = reload($wine);
    $elsewhere->at(market: 'germany')->volume = 720;
    $elsewhere->save();

    $result = $wine->lockDimensionalValuesForUpdate(function ($wine): string {
        $wine->at(market: 'germany')->volume += 30;

        return 'done';
    });

    expect($result)->toBe('done')
        ->and(stored($wine))->toBe(['market:germany' => ['volume' => 750]])
        ->and($wine->isDirty())->toBeFalse();
})->with('storages');

it('discards the changes of a callback that throws', function (string $class): void {
    $wine = reload(wine(['market:germany' => ['volume' => 700]], class: $class));

    expect(fn () => $wine->lockDimensionalValuesForUpdate(function ($wine): void {
        $wine->at(market: 'germany')->volume = 750;

        throw new RuntimeException('stale');
    }))->toThrow(RuntimeException::class, 'stale')
        ->and($wine->getDirtyDimensionalValues())->toBe([])
        ->and(stored($wine))->toBe(['market:germany' => ['volume' => 700]]);
})->with('storages');

it('requires a saved model', function (string $class): void {
    (new $class)->lockDimensionalValuesForUpdate(fn () => null);
})->with('storages')->throws(LogicException::class, 'not saved yet');

it('requires no unsaved values', function (string $class): void {
    $wine = wine(class: $class);
    $wine->name = 'Saperawi';

    $wine->lockDimensionalValuesForUpdate(fn () => null);
})->with('storages')->throws(LogicException::class, 'Save or discard the unsaved dimensional values');

it('fails for a deleted model', function (string $class): void {
    $wine = wine(class: $class);
    $class::query()->whereKey($wine->getKey())->delete();

    $wine->lockDimensionalValuesForUpdate(fn () => null);
})->with('storages')->throws(ModelNotFoundException::class);
