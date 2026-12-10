<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Model;
use Tipi\ContentDimensions\Exceptions\InvalidCoordinateException;
use Tipi\ContentDimensions\Exceptions\InvalidDimensionalModelException;
use Tipi\ContentDimensions\Tests\Fixtures\Models\Media;
use Tipi\ContentDimensions\Tests\Fixtures\Models\Wine;

/*
 | copyDimensionalValues(), inheritDimensionalValues() / at()->inheritAll()
 | and fillDimensionalRelations(), with pivot relations' copyFrom().
 */

function medium(string $path): int
{
    return (int) Media::query()->create(['path' => $path])->getKey();
}

/**
 * @return list<string>
 */
function mediaPathsAt(Model $wine, string $market): array
{
    return dimensions()->within(['market' => $market], static fn (): array => reload($wine)->media->pluck('path')->all());
}

it('copies the values stored at one context to another', function (string $class): void {
    $wine = wine([
        'locale:en' => ['name' => 'Saperavi'],
        'locale:de' => ['name' => 'Saperawi'],
        'locale:de|market:germany' => ['bottle_name' => 'Klassik'],
        'locale:de|market:russia' => ['bottle_name' => 'Klassik RU'],
    ], class: $class);

    $wine->copyDimensionalValues(from: ['locale' => 'de'], to: ['locale' => 'ka'])->save();

    expect(stored($wine))->toMatchArray([
        'locale:ka' => ['name' => 'Saperawi'],
        'locale:ka|market:germany' => ['bottle_name' => 'Klassik'],
        'locale:ka|market:russia' => ['bottle_name' => 'Klassik RU'],
    ])->and(stored($wine)['locale:de'])->toBe(['name' => 'Saperawi']);
})->with('storages');

it('keeps the target\'s own values unless asked to overwrite', function (): void {
    $wine = wine(['locale:de' => ['name' => 'Saperawi'], 'locale:ka' => ['name' => 'Saperavi KA']]);

    $wine->copyDimensionalValues(['locale' => 'de'], ['locale' => 'ka'])->save();
    expect(stored($wine)['locale:ka'])->toBe(['name' => 'Saperavi KA']);

    $wine->copyDimensionalValues(['locale' => 'de'], ['locale' => 'ka'], overwrite: true)->save();
    expect(stored($wine)['locale:ka'])->toBe(['name' => 'Saperawi']);
});

it('copies only the given attributes', function (): void {
    $wine = wine(['locale:de' => ['name' => 'Saperawi'], 'locale:de|market:germany' => ['bottle_name' => 'Klassik']]);

    $wine->copyDimensionalValues(['locale' => 'de'], ['locale' => 'ka'], attributes: ['bottle_name'])->save();

    expect(stored($wine))->not->toHaveKey('locale:ka')
        ->and(stored($wine))->toHaveKey('locale:ka|market:germany');
});

it('refuses contexts of different dimensions', function (): void {
    wine()->copyDimensionalValues(['locale' => 'de'], ['market' => 'germany']);
})->throws(InvalidArgumentException::class, 'same dimensions');

it('copies pivot relations when asked to, on save', function (string $class): void {
    $wine = wine(class: $class);
    $wine->media()->at(['market' => 'germany'])->attach(medium('germany/1'), ['collection' => 'images']);

    $wine->copyDimensionalValues(['market' => 'germany'], ['market' => 'russia'], relations: true);

    expect(mediaPathsAt($wine, 'russia'))->toBe([]);

    $wine->save();

    expect(mediaPathsAt($wine, 'russia'))->toBe(['germany/1'])
        ->and(mediaPathsAt($wine, 'germany'))->toBe(['germany/1']);
})->with('storages');

it('copies a relation\'s rows from another coordinate', function (string $class): void {
    $wine = wine(class: $class);
    $wine->media()->at(['market' => 'germany'])->attach([medium('g/image') => ['collection' => 'images'], medium('g/video') => ['collection' => 'videos']]);
    $wine->media()->at(['market' => 'russia'])->attach(medium('r/image'), ['collection' => 'images']);

    expect($wine->media()->at(['market' => 'russia'])->copyFrom(['market' => 'germany']))->toBe(0)
        ->and($wine->videos()->at(['market' => 'usa'])->copyFrom(['market' => 'germany']))->toBe(1)
        ->and(mediaPathsAt($wine, 'usa'))->toBe(['g/video'])
        ->and($wine->media()->at(['market' => 'russia'])->copyFrom(['market' => 'germany'], overwrite: true))->toBe(2)
        ->and(mediaPathsAt($wine, 'russia'))->toBe(['g/image', 'g/video']);
})->with('storages');

it('forgets everything stored exactly at a context', function (string $class): void {
    $wine = wine([
        'locale:en' => ['name' => 'Saperavi'],
        'market:default' => ['volume' => 750],
        'market:germany' => ['volume' => 700],
        'locale:de|market:germany' => ['bottle_name' => 'Klassik'],
        'locale:de|market:russia' => ['bottle_name' => 'Klassik RU'],
    ], class: $class);
    $wine->media()->at(['market' => 'germany'])->attach(medium('germany/1'), ['collection' => 'images']);
    $wine->media()->at(['market' => 'default'])->attach(medium('default/1'), ['collection' => 'images']);

    $wine->at(market: 'germany')->inheritAll()->save();

    expect(stored($wine))->toBe([
        'locale:de|market:russia' => ['bottle_name' => 'Klassik RU'],
        'locale:en' => ['name' => 'Saperavi'],
        'market:default' => ['volume' => 750],
    ])->and(mediaPathsAt($wine, 'germany'))->toBe(['default/1']);
})->with('storages');

it('syncs pivot relations filled before saving, in the save', function (string $class): void {
    [$a, $b] = [medium('a'), medium('b')];
    $wine = new $class;

    $wine->fillDimensionalValues(['locale:en' => ['name' => 'Saperavi']])
        ->fillDimensionalRelations(['media' => ['market:default' => [$a => ['collection' => 'images'], $b => ['collection' => 'images']], 'market:russia' => []]])
        ->save();

    expect(mediaPathsAt($wine, 'default'))->toBe(['a', 'b'])
        ->and(mediaPathsAt($wine, 'germany'))->toBe(['a', 'b'])
        ->and(mediaPathsAt($wine, 'russia'))->toBe([]);

    $wine->fillDimensionalRelations(['media' => ['market:default' => [$b => ['collection' => 'images']]]])->save();

    expect(mediaPathsAt($wine, 'default'))->toBe(['b']);
})->with('storages');

it('writes relations even when nothing else changed', function (): void {
    $wine = wine(['locale:en' => ['name' => 'Saperavi']]);

    $wine->fillDimensionalRelations(['media' => ['market:default' => [medium('a') => ['collection' => 'images']]]])->save();

    expect(mediaPathsAt($wine, 'default'))->toBe(['a']);
});

it('keeps relation writes pending when the save fails', function (): void {
    $wine = wine(['locale:en' => ['name' => 'Saperavi']]);
    $wine->fillDimensionalRelations(['media' => ['market:default' => [medium('a') => ['collection' => 'images']]]]);

    Wine::saved(static function (): void {
        throw new RuntimeException('failed');
    });

    expect(fn () => $wine->save())->toThrow(RuntimeException::class)
        ->and(mediaPathsAt($wine, 'default'))->toBe([])
        ->and($wine->hasPendingDimensionalRelationWrites())->toBeTrue();

    Wine::flushEventListeners();
    $wine->save();

    expect(mediaPathsAt($wine, 'default'))->toBe(['a']);
});

it('refuses relations that are not dimensional pivot relations', function (string $relation): void {
    wine()->fillDimensionalRelations([$relation => ['market:default' => []]]);
})->with(['prices', 'awards'])->throws(InvalidDimensionalModelException::class);

it('refuses coordinates of other dimensions', function (): void {
    wine()->fillDimensionalRelations(['media' => ['locale:en' => []]]);
})->throws(InvalidCoordinateException::class);
