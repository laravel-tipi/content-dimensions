<?php

declare(strict_types=1);

use Tipi\ContentDimensions\Tests\Fixtures\Models\Importer;
use Tipi\ContentDimensions\Tests\Fixtures\Models\Media;
use Tipi\ContentDimensions\Tests\Fixtures\Models\VariantJsonWine;
use Tipi\ContentDimensions\Tests\Fixtures\Models\VariantSharedWine;
use Tipi\ContentDimensions\Tests\Fixtures\Models\VariantWine;

/*
 | Dimensional relations of HasVariants models keep resolving at read time;
 | belongsTo reads its key through the variants.
 */

beforeEach(function (): void {
    $this->useVariants();
    useMarket('default');
    useLocale('en');
});

dataset('variant storages', [
    'table' => VariantWine::class,
    'json' => VariantJsonWine::class,
    'shared' => VariantSharedWine::class,
]);

it('falls back for pivot relations, each constrained relation separately', function (string $class): void {
    $wine = wine(['locale:en' => ['name' => 'Saperavi']], class: $class);

    foreach (['default' => ['images', 'videos'], 'germany' => ['images']] as $market => $collections) {
        foreach ($collections as $collection) {
            $wine->media()->at(['market' => $market])->attach(Media::query()->create(['path' => "{$market}/{$collection}"]), ['collection' => $collection]);
        }
    }

    useMarket('germany');
    $read = $class::query()->with(['images', 'videos'])->findOrFail($wine->getKey());

    expect($read->images->pluck('path')->all())->toBe(['germany/images'])
        ->and($read->videos->pluck('path')->all())->toBe(['default/videos']);
})->with('variant storages');

it('relates by the key its variant resolves', function (string $class): void {
    [$default, $german] = [Importer::query()->create(['name' => 'default']), Importer::query()->create(['name' => 'german'])];
    $wine = wine(['locale:en' => ['name' => 'Saperavi'], 'market:default' => ['importer_id' => $default->id], 'market:europe' => ['importer_id' => $german->id]], class: $class);

    useMarket('germany');

    expect(reload($wine)->importer->name)->toBe('german')
        ->and($class::query()->with('importer')->get()->first()->importer->name)->toBe('german')
        ->and($class::query()->whereHas('importer', fn ($query) => $query->where('name', 'german'))->count())->toBe(1);

    useMarket('russia');

    expect(reload($wine)->importer->name)->toBe('default')
        ->and($class::query()->whereHas('importer', fn ($query) => $query->where('name', 'german'))->count())->toBe(0);
})->with('variant storages');
