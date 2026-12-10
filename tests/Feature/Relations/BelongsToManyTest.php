<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\LazyLoadingViolationException;
use Illuminate\Support\Facades\DB;
use Tipi\ContentDimensions\Exceptions\ImplicitWriteNotAllowedException;
use Tipi\ContentDimensions\Exceptions\InvalidDimensionalModelException;
use Tipi\ContentDimensions\Relations\DimensionalBelongsToMany;
use Tipi\ContentDimensions\Tests\Fixtures\Dimensions\MarketDimension;
use Tipi\ContentDimensions\Tests\Fixtures\Models\BaseWine;
use Tipi\ContentDimensions\Tests\Fixtures\Models\Media;
use Tipi\ContentDimensions\Tests\Fixtures\Models\PlainMediaWine;
use Tipi\ContentDimensions\Tests\Fixtures\Models\UndeclaredMediaWine;

/*
 | BaseWine::media() varies by market (germany → eu → europe → default):
 | the pivot rows at the first market of the chain that has any are the
 | relation; images() and videos() are its collections.
 */

afterEach(function (): void {
    Model::preventLazyLoading(false);
});

/**
 * Media named after their market and collection, attached at the market.
 *
 * @param  array<string, list<string>>  $collections  market => collections, one medium each
 */
function attachMedia(BaseWine $wine, array $collections): void
{
    foreach ($collections as $market => $names) {
        foreach ($names as $position => $collection) {
            $media = Media::query()->create(['path' => "{$market}/{$collection}"]);
            $wine->media()->at(['market' => $market])->attach($media, ['collection' => $collection, 'position' => $position]);
        }
    }
}

/**
 * @return list<string>
 */
function paths(iterable $media): array
{
    return collect($media)->pluck('path')->all();
}

it('reads the related rows at the current market', function (string $class): void {
    $wine = wine(class: $class);
    attachMedia($wine, ['default' => ['images', 'videos'], 'germany' => ['images']]);

    useMarket('germany');
    expect(paths(reload($wine)->media))->toBe(['germany/images']);

    useMarket('usa');
    expect(paths(reload($wine)->media))->toBe(['default/images', 'default/videos']);
})->with('models');

it('falls back to the first market of the chain that has rows, as a whole', function (string $class): void {
    $wine = wine(class: $class);
    attachMedia($wine, ['default' => ['images', 'videos'], 'europe' => ['images', 'images']]);

    useMarket('germany');

    // germany → eu → europe: europe's set, not merged with default's.
    expect(paths(reload($wine)->media))->toBe(['europe/images', 'europe/images']);
})->with('storages');

it('falls back for each collection separately', function (string $class): void {
    $wine = wine(class: $class);
    attachMedia($wine, ['default' => ['images', 'videos'], 'germany' => ['images']]);

    useMarket('germany');
    $wine = reload($wine);

    expect(paths($wine->images))->toBe(['germany/images'])
        ->and(paths($wine->videos))->toBe(['default/videos']);
})->with('storages');

it('reads nothing when no market of the chain has rows', function (string $class): void {
    $wine = wine(class: $class);
    attachMedia($wine, ['usa' => ['images']]);

    useMarket('germany');

    expect(reload($wine)->media)->toBeEmpty();
})->with('storages');

it('reads at other values with at()', function (string $class): void {
    $wine = wine(class: $class);
    attachMedia($wine, ['default' => ['images'], 'usa' => ['videos']]);

    expect(paths($wine->media()->at(['market' => 'usa'])->get()))->toBe(['usa/videos'])
        ->and(paths($wine->media()->at(['market' => 'russia'])->get()))->toBe(['default/images']);
})->with('storages');

it('loads the relation again when read at another market', function (string $class): void {
    $wine = wine(class: $class);
    attachMedia($wine, ['default' => ['images'], 'germany' => ['videos']]);
    $wine = reload($wine);

    expect(paths($wine->media))->toBe(['default/images'])
        ->and(paths(dimensions()->within(['market' => 'germany'], static fn () => $wine->media)))->toBe(['germany/videos'])
        ->and(paths($wine->media))->toBe(['default/images']);
})->with('storages');

it('does not query again at the same market', function (string $class): void {
    $wine = wine(class: $class);
    attachMedia($wine, ['default' => ['images']]);
    $wine = reload($wine);
    $wine->media;

    // A locale change does not concern a market relation.
    expect(countQueries(static function () use ($wine): void {
        $wine->media;
        dimensions()->within(['locale' => 'de'], static fn () => $wine->media);
    }))->toBe(0);
})->with('storages');

it('eager loads every model in one query', function (string $class): void {
    $first = wine(class: $class);
    $second = wine(class: $class);
    attachMedia($first, ['default' => ['images'], 'germany' => ['videos']]);
    attachMedia($second, ['default' => ['images', 'videos']]);

    useMarket('germany');

    $queries = countQueries(function () use ($class, &$wines): void {
        $wines = $class::query()->with('media')->orderBy((new $class)->getKeyName())->get();
        $wines->each(static fn (BaseWine $wine) => $wine->media);
    });

    // The wines, (shared/table storage: nothing else) and the media.
    expect($queries)->toBe(2)
        ->and(paths($wines[0]->media))->toBe(['germany/videos'])
        ->and(paths($wines[1]->media))->toBe(['default/images', 'default/videos']);
})->with('storages');

it('eager loads refined relations, falling back separately', function (string $class): void {
    $wine = wine(class: $class);
    attachMedia($wine, ['default' => ['images', 'videos'], 'germany' => ['images']]);

    useMarket('germany');
    $loaded = $class::query()->with(['images', 'videos'])->findOrFail($wine->getKey());

    expect(paths($loaded->images))->toBe(['germany/images'])
        ->and(paths($loaded->videos))->toBe(['default/videos']);
})->with('storages');

it('reports the lazy load of another market when lazy loading is prevented', function (string $class): void {
    wine(class: $class);
    wine(class: $class);
    Model::preventLazyLoading();

    $wines = $class::query()->with('media')->get();

    expect($wines->first()->media)->toBeEmpty()
        ->and(fn () => dimensions()->within(['market' => 'usa'], static fn () => $wines->first()->media))
        ->toThrow(LazyLoadingViolationException::class);
})->with('storages');

it('serializes the relation as read at the current market', function (string $class): void {
    $wine = wine(class: $class);
    attachMedia($wine, ['default' => ['images'], 'usa' => ['videos']]);
    $wine = $class::query()->with('media')->findOrFail($wine->getKey());

    useMarket('usa');

    expect(collect($wine->toArray()['media'])->pluck('path')->all())->toBe(['usa/videos']);
})->with('storages');

it('queries existence and counts with fallback', function (string $class): void {
    $withGermanVideos = wine(class: $class);
    $withDefaultVideos = wine(class: $class);
    $withoutVideos = wine(class: $class);
    attachMedia($withGermanVideos, ['default' => ['images'], 'germany' => ['videos', 'videos']]);
    attachMedia($withDefaultVideos, ['default' => ['videos'], 'germany' => ['images']]);
    attachMedia($withoutVideos, ['germany' => ['images']]);

    useMarket('germany');
    $key = (new $class)->getKeyName();

    expect($class::query()->whereHas('videos')->orderBy($key)->pluck($key)->all())
        ->toEqual([$withGermanVideos->getKey(), $withDefaultVideos->getKey()])
        ->and($class::query()->whereHas('media', static fn ($query) => $query->where('path', 'default/images'))->pluck($key)->all())
        ->toBe([])
        ->and($class::query()->withCount('videos')->orderBy($key)->pluck('videos_count')->map(intval(...))->all())
        ->toBe([2, 1, 0]);
})->with('storages');

it('writes at the given market only', function (string $class): void {
    $wine = wine(class: $class);
    attachMedia($wine, ['default' => ['images'], 'germany' => ['images']]);
    $replacement = Media::query()->create(['path' => 'germany/new']);

    $wine->media()->at(['market' => 'germany'])->sync([$replacement->getKey() => ['collection' => 'images']]);

    useMarket('germany');
    expect(paths(reload($wine)->media))->toBe(['germany/new']);

    useMarket('usa');
    expect(paths(reload($wine)->media))->toBe(['default/images']);
})->with('storages');

it('detaches and updates pivots at the given market only', function (string $class): void {
    $wine = wine(class: $class);
    $media = Media::query()->create(['path' => 'shared']);
    $wine->media()->at(['market' => 'default'])->attach($media, ['collection' => 'images']);
    $wine->media()->at(['market' => 'germany'])->attach($media, ['collection' => 'images']);

    $wine->media()->at(['market' => 'germany'])->updateExistingPivot($media->getKey(), ['position' => 5]);
    $wine->media()->at(['market' => 'default'])->detach($media);

    expect(DB::table($wine->getTable().'_media')->get(['coordinate', 'position'])->map(static fn (object $row): array => (array) $row)->all())
        ->toEqual([['coordinate' => 'market:germany', 'position' => 5]]);
})->with('storages');

it('writes at the current market when markets allow implicit writes', function (string $class): void {
    $wine = wine(class: $class);
    $media = Media::query()->create(['path' => 'implicit']);

    expect(fn () => $wine->media()->attach($media, ['collection' => 'images']))->toThrow(ImplicitWriteNotAllowedException::class);

    app(MarketDimension::class)->implicitWrites = true;
    useMarket('usa');
    $wine->media()->attach($media, ['collection' => 'images']);

    expect(DB::table($wine->getTable().'_media')->value('coordinate'))->toBe('market:usa');
})->with('storages');

it('needs the relation declared', function (): void {
    expect(fn () => (new UndeclaredMediaWine)->gallery())->toThrow(InvalidDimensionalModelException::class, 'is not dimensional');
});

it('needs a declared relation built with its dimensional method', function (): void {
    expect(fn () => (new PlainMediaWine)->gallery())->toThrow(InvalidDimensionalModelException::class, 'build it with dimensionalBelongsToMany()');
});

it('keeps plain relations plain', function (string $class): void {
    expect((new $class)->awards())->not->toBeInstanceOf(DimensionalBelongsToMany::class)
        ->and((new $class)->media())->toBeInstanceOf(DimensionalBelongsToMany::class)
        ->and((new $class)->getDimensionalAttributes())->not->toContain('media');
})->with('storages');

it('marks a market explicitly empty with sync([])', function (string $class): void {
    $wine = wine(class: $class);
    attachMedia($wine, ['default' => ['images', 'videos'], 'germany' => ['images']]);

    $changes = $wine->media()->at(['market' => 'germany'])->sync([]);

    useMarket('germany');
    $loaded = reload($wine);

    expect($changes['detached'])->toHaveCount(1)
        ->and($loaded->media)->toBeEmpty()
        ->and($class::query()->with('media')->findOrFail($wine->getKey())->media)->toBeEmpty()
        ->and($class::query()->whereHas('media')->exists())->toBeFalse()
        ->and(dimensions()->within(['market' => 'usa'], static fn () => paths(reload($wine)->media)))->toBe(['default/images', 'default/videos']);
})->with('storages');

it('keeps the empty mark when nothing is synced without detaching', function (string $class): void {
    $wine = wine(class: $class);
    attachMedia($wine, ['default' => ['images']]);
    $wine->media()->at(['market' => 'germany'])->sync([]);

    $changes = $wine->media()->at(['market' => 'germany'])->syncWithoutDetaching([]);

    useMarket('germany');

    expect($changes)->toBe(['attached' => [], 'detached' => [], 'updated' => []])
        ->and(reload($wine)->media)->toBeEmpty();
})->with('storages');

it('marks one collection empty while the others fall back', function (string $class): void {
    $wine = wine(class: $class);
    attachMedia($wine, ['default' => ['images', 'videos']]);

    $wine->images()->at(['market' => 'germany'])->sync([]);

    useMarket('germany');
    $loaded = reload($wine);

    expect($loaded->images)->toBeEmpty()
        ->and(paths($loaded->videos))->toBe(['default/videos'])
        ->and(DB::table($wine->getTable().'_media')->whereNull('media_id')->value('collection'))->toBe('images');
})->with('storages');

it('removes the empty mark when media are attached', function (string $class): void {
    $wine = wine(class: $class);
    attachMedia($wine, ['default' => ['images']]);
    $wine->media()->at(['market' => 'germany'])->sync([]);

    attachMedia($wine, ['germany' => ['videos']]);

    useMarket('germany');

    expect(paths(reload($wine)->media))->toBe(['germany/videos'])
        ->and(DB::table($wine->getTable().'_media')->whereNull('media_id')->count())->toBe(0);
})->with('storages');

it('falls back again after inherit()', function (string $class): void {
    $wine = wine(class: $class);
    attachMedia($wine, ['default' => ['images'], 'germany' => ['videos']]);
    $wine->media()->at(['market' => 'eu'])->sync([]);

    $wine->media()->at(['market' => 'germany'])->inherit();
    $wine->media()->at(['market' => 'eu'])->inherit();

    useMarket('germany');

    expect(paths(reload($wine)->media))->toBe(['default/images'])
        ->and(DB::table($wine->getTable().'_media')->count())->toBe(1);
})->with('storages');
