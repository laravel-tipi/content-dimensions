<?php

declare(strict_types=1);

use Illuminate\Testing\PendingCommand;
use Tipi\ContentDimensions\Tests\Fixtures\Models\JsonWine;
use Tipi\ContentDimensions\Tests\Fixtures\Models\Media;
use Tipi\ContentDimensions\Tests\Fixtures\Models\VariantJsonWine;
use Tipi\ContentDimensions\Tests\Fixtures\Models\Wine;

/*
 | php artisan content-dimensions:rename-value moves values and pivot
 | relation rows from one value of a dimension to another.
 */

function renameValue(array $models, string $from, string $to, array $options = []): PendingCommand
{
    return test()->artisan('content-dimensions:rename-value', ['dimension' => 'market', 'from' => $from, 'to' => $to, '--model' => $models, ...$options]);
}

it('moves values and pivot rows to the new value', function (string $class): void {
    $wine = wine(['market:germany' => ['volume' => 700], 'locale:de|market:germany' => ['bottle_name' => 'Klassik'], 'market:default' => ['volume' => 750]], class: $class);
    $wine->media()->at(['market' => 'germany'])->attach(Media::query()->create(['path' => 'g'])->getKey(), ['collection' => 'images']);

    renameValue([$class], 'germany', 'usa')->expectsOutputToContain('1 models moved')->assertSuccessful();

    expect(stored($wine))->toBe([
        'locale:de|market:usa' => ['bottle_name' => 'Klassik'],
        'market:default' => ['volume' => 750],
        'market:usa' => ['volume' => 700],
    ])->and(dimensions()->within(['market' => 'usa'], fn () => reload($wine)->media->pluck('path')->all()))->toBe(['g'])
        ->and(dimensions()->within(['market' => 'germany'], fn () => reload($wine)->media->pluck('path')->all()))->toBe([]);
})->with('storages');

it('changes nothing when values exist at both values', function (): void {
    $kept = wine(['market:germany' => ['volume' => 500]]);
    $clash = wine(['market:germany' => ['volume' => 700], 'market:usa' => ['volume' => 750]]);

    renameValue([Wine::class], 'germany', 'usa')->expectsOutputToContain('nothing was changed')->assertFailed();

    expect(stored($kept))->toBe(['market:germany' => ['volume' => 500]])
        ->and(stored($clash))->toBe(['market:germany' => ['volume' => 700], 'market:usa' => ['volume' => 750]]);
});

it('keeps the values at the new value when merging', function (): void {
    $wine = wine(['market:germany' => ['volume' => 700, 'bottle' => ['shape' => 'flute']], 'market:usa' => ['volume' => 750]]);

    renameValue([Wine::class], 'germany', 'usa', ['--merge' => true])->assertSuccessful();

    expect(stored($wine))->toEqual(['market:usa' => ['bottle' => ['shape' => 'flute'], 'volume' => 750]]);
});

it('reports without changing anything on a dry run', function (): void {
    $wine = wine(['market:germany' => ['volume' => 700]], class: JsonWine::class);

    renameValue([JsonWine::class], 'germany', 'usa', ['--dry-run' => true])->expectsOutputToContain('1 models would change')->assertSuccessful();

    expect(stored($wine))->toBe(['market:germany' => ['volume' => 700]]);
});

it('warns about relations it does not rename', function (): void {
    renameValue([Wine::class], 'germany', 'usa')->expectsOutputToContain('are not pivot relations')->assertSuccessful();
});

it('updates the variants of the models it moves', function (): void {
    $this->useVariants();
    $wine = wine(['locale:en' => ['name' => 'Saperavi'], 'market:germany' => ['volume' => 700], 'market:default' => ['volume' => 750]], class: VariantJsonWine::class);

    renameValue([VariantJsonWine::class], 'germany', 'russia')->assertSuccessful();

    expect(variantRows($wine, 'market'))->toBe([
        'default' => ['volume' => 750, 'volume_src' => 'market:default'],
        'germany' => ['volume' => 750, 'volume_src' => 'market:default'],
        'russia' => ['volume' => 700, 'volume_src' => 'market:russia'],
    ]);
});
