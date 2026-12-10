<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Tipi\ContentDimensions\Tests\Fixtures\Models\BaseWine;
use Tipi\ContentDimensions\Tests\Fixtures\Models\Tag;
use Tipi\ContentDimensions\Tests\Fixtures\Models\Wine;

/*
 | BaseWine::tags() (morphToMany) and Tag::wines() (morphedByMany) vary by
 | market: taggables has a coordinate column.
 */

/**
 * @param  array<string, list<string>>  $tags  market => tag names
 */
function tag(BaseWine $wine, array $tags): void
{
    foreach ($tags as $market => $names) {
        foreach ($names as $name) {
            $wine->tags()->at(['market' => $market])->attach(Tag::query()->firstOrCreate(['name' => $name]));
        }
    }
}

it('reads the tags at the first market of the chain that has any', function (string $class): void {
    $wine = wine(class: $class);
    tag($wine, ['default' => ['classic', 'red'], 'eu' => ['organic']]);

    useMarket('germany');
    expect(reload($wine)->tags->pluck('name')->all())->toBe(['organic']);

    useMarket('usa');
    expect(reload($wine)->tags->pluck('name')->all())->toBe(['classic', 'red']);
})->with('storages');

it('ranks only the pivot rows of the model\'s type', function (string $class): void {
    $wine = wine(class: $class);
    tag($wine, ['default' => ['classic']]);
    DB::table('taggables')->insert(['tag_id' => Tag::query()->create(['name' => 'other'])->id, 'taggable_type' => 'other', 'taggable_id' => $wine->getKey(), 'coordinate' => 'market:germany']);

    useMarket('germany');

    expect(reload($wine)->tags->pluck('name')->all())->toBe(['classic'])
        ->and($class::query()->withCount('tags')->value('tags_count'))->toEqual(1);
})->with('storages');

it('reads the inverse side at the first market that has the tag\'s rows', function (): void {
    $first = wine();
    $second = wine();
    tag($first, ['default' => ['classic']]);
    tag($second, ['default' => ['classic']]);

    $classic = Tag::query()->where('name', 'classic')->firstOrFail();
    $ids = static fn (): array => $classic->wines()->get()->pluck('id')->sort()->values()->all();

    // The tag's set falls back as a whole: germany has none of its rows yet.
    useMarket('germany');
    expect($ids())->toEqual([$first->id, $second->id]);

    tag($second, ['germany' => ['classic']]);
    expect($ids())->toEqual([$second->id])
        ->and($classic->wines->pluck('id')->all())->toEqual([$second->id])
        ->and(dimensions()->within(['market' => 'usa'], static fn () => $classic->wines->pluck('id')->sort()->values()->all()))->toEqual([$first->id, $second->id])
        ->and($classic->wines()->getRelated())->toBeInstanceOf(Wine::class);
});

it('syncs at the given market only', function (string $class): void {
    $wine = wine(class: $class);
    tag($wine, ['default' => ['classic'], 'germany' => ['organic']]);

    $wine->tags()->at(['market' => 'germany'])->sync([Tag::query()->create(['name' => 'new'])->id]);

    expect(DB::table('taggables')->orderBy('coordinate')->pluck('coordinate')->all())->toBe(['market:default', 'market:germany'])
        ->and(dimensions()->within(['market' => 'germany'], static fn () => reload($wine)->tags->pluck('name')->all()))->toBe(['new']);
})->with('storages');
