<?php

declare(strict_types=1);

use Tipi\ContentDimensions\Exceptions\ImplicitWriteNotAllowedException;
use Tipi\ContentDimensions\Tests\Fixtures\Models\Importer;
use Tipi\ContentDimensions\Tests\Fixtures\Models\Media;

/*
 | BaseWine::sponsor() is a morph-to relation whose type and key
 | (sponsor_type, sponsor_id) vary by market.
 */

it('relates to the model the type and key name at the current market, with fallback', function (string $class): void {
    $importer = Importer::query()->create(['name' => 'importer']);
    $media = Media::query()->create(['path' => 'sponsor.jpg']);
    $wine = wine(class: $class);
    $wine->sponsor()->at(['market' => 'default'])->associate($importer);
    $wine->sponsor()->at(['market' => 'germany'])->associate($media)->save();

    useMarket('germany');
    expect(reload($wine)->sponsor)->toBeInstanceOf(Media::class);

    useMarket('usa');
    expect(reload($wine)->sponsor->name)->toBe('importer');
})->with('storages');

it('eager loads every type, and again at another market', function (string $class): void {
    $importer = Importer::query()->create(['name' => 'importer']);
    $media = Media::query()->create(['path' => 'sponsor.jpg']);
    $first = wine(class: $class);
    $first->sponsor()->at(['market' => 'default'])->associate($importer)->save();
    $second = wine(class: $class);
    $second->sponsor()->at(['market' => 'default'])->associate($media);
    $second->sponsor()->at(['market' => 'usa'])->associate($importer)->save();

    $wines = $class::query()->withDimensionalValues()->with('sponsor')->orderBy((new $class)->getKeyName())->get();

    expect($wines->map(static fn ($wine): string => $wine->sponsor::class)->all())->toBe([Importer::class, Media::class])
        ->and(dimensions()->within(['market' => 'usa'], static fn () => $wines[1]->sponsor::class))->toBe(Importer::class);
})->with('storages');

it('writes the type and key together', function (string $class): void {
    $importer = Importer::query()->create(['name' => 'importer']);
    $wine = wine(class: $class);

    expect(fn () => $wine->sponsor()->associate($importer))->toThrow(ImplicitWriteNotAllowedException::class);

    $wine->sponsor()->at(['market' => 'usa'])->associate($importer)->save();

    expect(stored($wine)['market:usa'])->toEqual(['sponsor_id' => $importer->id, 'sponsor_type' => Importer::class]);

    $wine->sponsor()->at(['market' => 'usa'])->dissociate()->save();

    expect(stored($wine))->not->toHaveKey('market:usa');
})->with('storages');

it('does not query its existence', function (string $class): void {
    expect(fn () => $class::query()->whereHasMorph('sponsor', [Importer::class])->get())->toThrow(LogicException::class);
})->with('storages');
