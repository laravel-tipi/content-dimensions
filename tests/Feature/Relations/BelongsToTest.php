<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\LazyLoadingViolationException;
use Tipi\ContentDimensions\Exceptions\ImplicitWriteNotAllowedException;
use Tipi\ContentDimensions\Exceptions\InvalidDimensionalModelException;
use Tipi\ContentDimensions\Tests\Fixtures\Models\Importer;
use Tipi\ContentDimensions\Tests\Fixtures\Models\PlainImporterWine;

/*
 | BaseWine::importer() belongs to the importer that importer_id, a
 | market-dimensional attribute, names at the current market.
 */

afterEach(function (): void {
    Model::preventLazyLoading(false);
});

it('relates to the model the key names at the current market, with fallback', function (string $class): void {
    [$default, $german] = [Importer::query()->create(['name' => 'default']), Importer::query()->create(['name' => 'german'])];
    $wine = wine(['market:default' => ['importer_id' => $default->id], 'market:germany' => ['importer_id' => $german->id]], class: $class);

    useMarket('germany');
    expect(reload($wine)->importer->name)->toBe('german');

    useMarket('usa');
    expect(reload($wine)->importer->name)->toBe('default');

    useMarket('eu');
    expect(reload($wine)->importer->name)->toBe('default');
})->with('models');

it('reads null without a key in the chain', function (string $class): void {
    $wine = wine(['market:usa' => ['importer_id' => Importer::query()->create(['name' => 'usa'])->id]], class: $class);

    useMarket('germany');

    expect(reload($wine)->importer)->toBeNull();
})->with('storages');

it('loads the relation again at another market', function (string $class): void {
    [$default, $german] = [Importer::query()->create(['name' => 'default']), Importer::query()->create(['name' => 'german'])];
    $wine = reload(wine(['market:default' => ['importer_id' => $default->id], 'market:germany' => ['importer_id' => $german->id]], class: $class));

    expect($wine->importer->name)->toBe('default')
        ->and(dimensions()->within(['market' => 'germany'], static fn () => $wine->importer->name))->toBe('german')
        ->and($wine->importer->name)->toBe('default');
})->with('storages');

it('eager loads by the keys at the current market', function (string $class): void {
    [$default, $german] = [Importer::query()->create(['name' => 'default']), Importer::query()->create(['name' => 'german'])];
    wine(['market:default' => ['importer_id' => $default->id], 'market:germany' => ['importer_id' => $german->id]], class: $class);
    wine(['market:default' => ['importer_id' => $default->id]], class: $class);

    useMarket('germany');
    Model::preventLazyLoading();
    $wines = $class::query()->withDimensionalValues()->with('importer')->orderBy((new $class)->getKeyName())->get();

    expect($wines->map(static fn ($wine): ?string => $wine->importer?->name)->all())->toBe(['german', 'default'])
        ->and(fn () => dimensions()->within(['market' => 'usa'], static fn () => $wines->first()->importer))
        ->toThrow(LazyLoadingViolationException::class);
})->with('storages');

it('queries existence by the key at the current market', function (string $class): void {
    $german = Importer::query()->create(['name' => 'german']);
    $withGerman = wine(['market:germany' => ['importer_id' => $german->id]], class: $class);
    wine(['market:usa' => ['importer_id' => $german->id]], class: $class);

    useMarket('germany');
    $key = (new $class)->getKeyName();

    expect($class::query()->whereHas('importer')->pluck($key)->all())->toEqual([$withGerman->getKey()])
        ->and($class::query()->whereHas('importer', static fn ($query) => $query->where('name', 'german'))->count())->toBe(1)
        ->and($class::query()->whereDoesntHave('importer')->count())->toBe(1);
})->with('storages');

it('associates and dissociates at the given market', function (string $class): void {
    $german = Importer::query()->create(['name' => 'german']);
    $wine = wine(class: $class);

    expect(fn () => $wine->importer()->associate($german))->toThrow(ImplicitWriteNotAllowedException::class);

    $wine->importer()->at(['market' => 'germany'])->associate($german)->save();

    useMarket('germany');
    expect(reload($wine)->importer->name)->toBe('german');

    $wine->importer()->at(['market' => 'germany'])->dissociate()->save();
    expect(reload($wine)->importer)->toBeNull();
})->with('storages');

it('needs its key declared dimensional', function (): void {
    expect(fn () => (new PlainImporterWine)->distributor())->toThrow(InvalidDimensionalModelException::class, 'is not a dimensional attribute')
        ->and(fn () => (new PlainImporterWine)->plainImporter())->toThrow(InvalidDimensionalModelException::class, 'build it with dimensionalBelongsTo()');
});
