<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Tipi\ContentDimensions\Tests\Fixtures\Models\SoftJsonWine;
use Tipi\ContentDimensions\Tests\Fixtures\Models\SoftSharedWine;
use Tipi\ContentDimensions\Tests\Fixtures\Models\SoftWine;

beforeEach(function (): void {
    useMarket('germany');
    useLocale('de');
});

/*
 | Dirty tracking
 */

it('tracks unsaved values like columns', function (string $class): void {
    $wine = reload(wine(['locale:de' => ['name' => 'Saperawi']], class: $class));

    expect($wine->isDirty())->toBeFalse();

    $wine->name = 'Saperawi 2020';
    $wine->at(market: 'eu')->volume = 700;

    expect($wine->isDirty())->toBeTrue()
        ->and($wine->isDirty('name'))->toBeTrue()
        ->and($wine->isDirty('volume', 'abv'))->toBeTrue()
        ->and($wine->isDirty('bottle_name'))->toBeFalse()
        ->and($wine->getDirtyDimensionalValues())->toBe([
            'locale:de' => ['name' => 'Saperawi 2020'],
            'market:eu' => ['volume' => 700],
        ]);

    $wine->save();

    expect($wine->isDirty())->toBeFalse()
        ->and($wine->wasChanged('name'))->toBeTrue()
        ->and($wine->wasChanged('volume'))->toBeTrue()
        ->and($wine->wasChanged('bottle_name'))->toBeFalse()
        ->and($wine->getDirtyDimensionalValues())->toBe([]);
})->with('models');

it('does not count values of an insert as changed', function (string $class): void {
    $wine = wine(['locale:de' => ['name' => 'Saperawi']], class: $class);

    expect($wine->wasChanged('name'))->toBeFalse();
})->with('storages');

it('discards unsaved values', function (string $class): void {
    $wine = reload(wine(['locale:de' => ['name' => 'Saperawi']], class: $class));
    $wine->name = 'Changed';

    $wine->discardChanges();

    expect($wine->name)->toBe('Saperawi')
        ->and($wine->isDirty())->toBeFalse();
})->with('storages');

it('discards unsaved values on refresh and reloads stored ones', function (string $class): void {
    $wine = reload(wine(['locale:de' => ['name' => 'Saperawi']], class: $class));
    $wine->name;
    $wine->name = 'Changed';

    $elsewhere = reload($wine);
    $elsewhere->name = 'Elsewhere';
    $elsewhere->save();

    expect($wine->refresh()->name)->toBe('Elsewhere')
        ->and($wine->isDirty())->toBeFalse();
})->with('storages');

/*
 | Saving
 */

it('updates the model when only values changed', function (string $class): void {
    $wine = reload(wine(['locale:de' => ['name' => 'Saperawi']], class: $class));
    $updated = 0;
    $class::updated(function () use (&$updated): void {
        $updated++;
    });

    $wine->name = 'Saperawi 2020';

    expect($wine->save())->toBeTrue()
        ->and($updated)->toBe(1)
        ->and(stored($wine))->toBe(['locale:de' => ['name' => 'Saperawi 2020']]);
})->with('models');

it('touches the timestamp when only values changed', function (string $class): void {
    $wine = reload(wine(['locale:de' => ['name' => 'Saperawi']], class: $class));
    $this->travel(1)->hours();

    $wine->name = 'Saperawi 2020';
    $wine->save();

    expect($wine->updated_at->greaterThan($wine->created_at))->toBeTrue();
})->with('storages');

it('includes values changed by listeners before the write', function (string $class, string $event): void {
    $class::{$event}(function ($wine): void {
        $wine->at(market: 'germany')->volume = 750;
    });

    $wine = wine(['locale:de' => ['name' => 'Saperawi']], class: $class);

    expect(stored($wine))->toBe(['locale:de' => ['name' => 'Saperawi'], 'market:germany' => ['volume' => 750]]);
})->with('storages')->with(['saving', 'creating']);

it('shows listeners after the write everything stored and dirty', function (string $class): void {
    $seen = [];
    $class::created(function ($wine) use (&$seen): void {
        $seen = ['stored' => stored($wine), 'dirty' => $wine->isDirty('name'), 'values' => $wine->getDirtyDimensionalValues()];
    });

    wine(['locale:de' => ['name' => 'Saperawi']], class: $class);

    expect($seen)->toBe([
        'stored' => ['locale:de' => ['name' => 'Saperawi']],
        'dirty' => true,
        'values' => ['locale:de' => ['name' => 'Saperawi']],
    ]);
})->with('storages');

it('keeps values changed by listeners after the write pending', function (string $class): void {
    $class::saved(function ($wine): void {
        if ($wine->name === 'Saperawi') {
            $wine->name = 'Later';
        }
    });

    $wine = wine(['locale:de' => ['name' => 'Saperawi']], class: $class);

    expect(stored($wine))->toBe(['locale:de' => ['name' => 'Saperawi']])
        ->and($wine->getDirtyDimensionalValues())->toBe(['locale:de' => ['name' => 'Later']]);
})->with('storages');

it('writes values with events disabled', function (string $class): void {
    $wine = new $class;
    $wine->name = 'Saperawi';
    $wine->saveQuietly();

    expect(stored($wine))->toBe(['locale:de' => ['name' => 'Saperawi']]);
})->with('storages');

it('rolls back a failed save and keeps its changes pending', function (string $class): void {
    $class::saved(function (): void {
        throw new RuntimeException('boom');
    });

    $wine = new $class;
    $wine->name = 'Saperawi';

    expect(fn () => $wine->save())->toThrow(RuntimeException::class, 'boom')
        ->and($wine->exists)->toBeFalse()
        ->and($wine->getKey())->toBeNull()
        ->and($wine->getDirtyDimensionalValues())->toBe(['locale:de' => ['name' => 'Saperawi']])
        ->and($class::query()->count())->toBe(0)
        ->and(DB::table('dimensional_values')->count())->toBe(0);

    $class::flushEventListeners();
    $wine->save();

    expect(stored($wine))->toBe(['locale:de' => ['name' => 'Saperawi']])
        ->and($wine->exists)->toBeTrue();
})->with('models');

it('restores what was loaded after a failed update', function (string $class): void {
    $wine = reload(wine(['locale:de' => ['name' => 'Saperawi']], class: $class));
    $wine->name;

    $class::updated(function (): void {
        throw new RuntimeException('boom');
    });

    $wine->name = 'Changed';

    expect(fn () => $wine->save())->toThrow(RuntimeException::class)
        ->and($wine->getDirtyDimensionalValues())->toBe(['locale:de' => ['name' => 'Changed']])
        ->and($wine->getDimensionalValue('name'))->toBe('Changed')
        ->and(stored($wine))->toBe(['locale:de' => ['name' => 'Saperawi']]);

    $wine->discardChanges();

    expect($wine->name)->toBe('Saperawi');
})->with('storages');

it('replicates values as unsaved changes', function (string $class): void {
    $wine = reload(wine([
        'locale:de' => ['name' => 'Saperawi'],
        'market:germany' => ['volume' => 750],
    ], class: $class));

    $copy = $wine->replicate(['volume']);

    expect($copy->exists)->toBeFalse()
        ->and($copy->getDirtyDimensionalValues())->toBe(['locale:de' => ['name' => 'Saperawi']]);

    $copy->save();

    expect(stored($copy))->toBe(['locale:de' => ['name' => 'Saperawi']])
        ->and(stored($wine))->toBe(['locale:de' => ['name' => 'Saperawi'], 'market:germany' => ['volume' => 750]]);
})->with('storages');

/*
 | Deleting
 */

it('deletes the values with the model', function (string $class): void {
    $wine = wine(['locale:de' => ['name' => 'Saperawi'], 'market:germany' => ['volume' => 750]], class: $class);
    $other = wine(['locale:de' => ['name' => 'Other']], class: $class);

    $method = method_exists($class, 'forceDelete') ? 'forceDelete' : 'delete';
    reload($wine)->{$method}();

    expect(leftoverValues($class, $wine->getKey()))->toBe(0)
        ->and($class::query()->whereKey($wine->getKey())->exists())->toBeFalse()
        ->and(stored($other))->toBe(['locale:de' => ['name' => 'Other']]);
})->with('models');

it('keeps the values on a soft delete', function (string $class): void {
    $wine = wine(['locale:de' => ['name' => 'Saperawi']], class: $class);

    $wine->delete();

    expect($class::withTrashed()->find($wine->getKey())->name)->toBe('Saperawi');
})->with([
    'table' => SoftWine::class,
    'json' => SoftJsonWine::class,
    'shared' => SoftSharedWine::class,
]);

it('keeps the values when a listener cancels the delete', function (string $class): void {
    $wine = wine(['locale:de' => ['name' => 'Saperawi']], class: $class);
    $class::deleting(fn (): bool => false);

    expect($wine->delete())->toBeFalse()
        ->and(stored($wine))->toBe(['locale:de' => ['name' => 'Saperawi']]);
})->with('storages');

/*
 | Serialization
 */

it('serializes dimensional attributes at the current coordinate', function (string $class): void {
    $wine = reload(wine([
        'locale:de' => ['name' => 'Saperawi'],
        'locale:en|market:default' => ['bottle_name' => 'Saperavi'],
        'market:germany' => ['volume' => 750],
    ], ['abv' => 13.5], $class));

    expect($wine->toArray())->toMatchArray([
        'name' => 'Saperawi',
        'bottle_name' => 'Saperavi',
        'back_label' => null,
        'volume' => 750,
        'bottle' => null,
    ])->and($wine->toArray())->not->toHaveKey('dimensional_values');

    expect(dimensions()->within(['locale' => 'en', 'market' => 'usa'], fn (): array => $wine->toArray()))
        ->toMatchArray(['name' => null, 'bottle_name' => 'Saperavi', 'volume' => null]);
})->with('storages');

it('respects hidden and visible', function (string $class): void {
    $wine = reload(wine(['locale:de' => ['name' => 'Saperawi']], class: $class));

    expect($wine->makeHidden('name')->toArray())->not->toHaveKey('name')
        ->and($wine->setVisible(['id', 'volume'])->toArray())->toHaveKeys(['id', 'volume'])
        ->and($wine->setVisible(['id', 'volume'])->toArray())->not->toHaveKey('bottle_name');
})->with('storages');

it('includes the rows when made visible', function (string $class): void {
    $wine = reload(wine(['locale:de' => ['name' => 'Saperawi']], class: $class));
    $wine->name;

    expect($wine->makeVisible('dimensionalValues')->toArray())->toHaveKey('dimensional_values');
})->with('row storages');
