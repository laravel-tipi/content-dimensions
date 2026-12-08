<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Tipi\ContentDimensions\Tests\Fixtures\Models\SoftWine;
use Tipi\ContentDimensions\Tests\Fixtures\Models\UntimedWine;
use Tipi\ContentDimensions\Tests\Fixtures\Models\Wine;

beforeEach(function (): void {
    useMarket('germany');
    useLocale('de');
});

dataset('wines', [
    'timestamps' => Wine::class,
    'no timestamps' => UntimedWine::class,
    'soft deletes' => SoftWine::class,
]);

function table(string $class): string
{
    return (new $class)->dimensionalValues()->getRelated()->getTable();
}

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
        ->and($wine->getDirty())->toBe([])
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
})->with('wines');

it('does not count values of an insert as changed', function (): void {
    $wine = wine(['locale:de' => ['name' => 'Saperawi']]);

    expect($wine->wasChanged('name'))->toBeFalse();
});

it('discards unsaved values', function (): void {
    $wine = reload(wine(['locale:de' => ['name' => 'Saperawi']]));
    $wine->name = 'Changed';

    $wine->discardChanges();

    expect($wine->name)->toBe('Saperawi')
        ->and($wine->isDirty())->toBeFalse();
});

it('discards unsaved values on refresh and reloads stored ones', function (): void {
    $wine = reload(wine(['locale:de' => ['name' => 'Saperawi']]));
    $wine->name;
    $wine->name = 'Changed';

    DB::table('wine_dimensional_values')->update(['name' => 'Elsewhere']);

    expect($wine->refresh()->name)->toBe('Elsewhere')
        ->and($wine->isDirty())->toBeFalse();
});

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
        ->and(rows(table($class)))->toBe(['locale:de' => ['name' => 'Saperawi 2020']]);
})->with('wines');

it('touches the timestamp when only values changed', function (): void {
    $wine = reload(wine(['locale:de' => ['name' => 'Saperawi']]));
    $this->travel(1)->hours();

    $wine->name = 'Saperawi 2020';
    $wine->save();

    expect($wine->updated_at->greaterThan($wine->created_at))->toBeTrue();
});

it('includes values changed by listeners before the write', function (string $event): void {
    Wine::{$event}(function (Wine $wine): void {
        $wine->at(market: 'germany')->volume = 750;
    });

    wine(['locale:de' => ['name' => 'Saperawi']]);

    expect(rows())->toBe(['locale:de' => ['name' => 'Saperawi'], 'market:germany' => ['volume' => 750]]);
})->with(['saving', 'creating']);

it('shows listeners after the write everything stored and dirty', function (): void {
    $seen = [];
    Wine::created(function (Wine $wine) use (&$seen): void {
        $seen = ['rows' => rows(), 'dirty' => $wine->isDirty('name'), 'values' => $wine->getDirtyDimensionalValues()];
    });

    wine(['locale:de' => ['name' => 'Saperawi']]);

    expect($seen)->toBe([
        'rows' => ['locale:de' => ['name' => 'Saperawi']],
        'dirty' => true,
        'values' => ['locale:de' => ['name' => 'Saperawi']],
    ]);
});

it('keeps values changed by listeners after the write pending', function (): void {
    Wine::saved(function (Wine $wine): void {
        if ($wine->name === 'Saperawi') {
            $wine->name = 'Later';
        }
    });

    $wine = wine(['locale:de' => ['name' => 'Saperawi']]);

    expect(rows())->toBe(['locale:de' => ['name' => 'Saperawi']])
        ->and($wine->getDirtyDimensionalValues())->toBe(['locale:de' => ['name' => 'Later']]);
});

it('writes values with events disabled', function (): void {
    $wine = new Wine;
    $wine->name = 'Saperawi';
    $wine->saveQuietly();

    expect(rows())->toBe(['locale:de' => ['name' => 'Saperawi']]);
});

it('rolls back a failed save and keeps its changes pending', function (): void {
    Wine::saved(function (): void {
        throw new RuntimeException('boom');
    });

    $wine = new Wine;
    $wine->name = 'Saperawi';

    expect(fn () => $wine->save())->toThrow(RuntimeException::class, 'boom')
        ->and($wine->exists)->toBeFalse()
        ->and($wine->getKey())->toBeNull()
        ->and($wine->getDirtyDimensionalValues())->toBe(['locale:de' => ['name' => 'Saperawi']])
        ->and(rows())->toBe([])
        ->and(DB::table('wines')->count())->toBe(0);

    Wine::flushEventListeners();
    $wine->save();

    expect(rows())->toBe(['locale:de' => ['name' => 'Saperawi']])
        ->and($wine->exists)->toBeTrue();
});

it('restores the loaded rows after a failed update', function (): void {
    $wine = reload(wine(['locale:de' => ['name' => 'Saperawi']]));
    $wine->name;

    Wine::updated(function (): void {
        throw new RuntimeException('boom');
    });

    $wine->name = 'Changed';

    expect(fn () => $wine->save())->toThrow(RuntimeException::class)
        ->and($wine->getDirtyDimensionalValues())->toBe(['locale:de' => ['name' => 'Changed']])
        ->and($wine->getDimensionalValue('name', fallback: false))->toBe('Changed')
        ->and(rows())->toBe(['locale:de' => ['name' => 'Saperawi']]);

    $wine->discardChanges();

    expect($wine->name)->toBe('Saperawi');
});

it('replicates values as unsaved changes', function (): void {
    $wine = reload(wine([
        'locale:de' => ['name' => 'Saperawi'],
        'market:germany' => ['volume' => 750],
    ]));

    $copy = $wine->replicate(['volume']);

    expect($copy->exists)->toBeFalse()
        ->and($copy->getDirtyDimensionalValues())->toBe(['locale:de' => ['name' => 'Saperawi']]);

    $copy->save();

    expect(DB::table('wine_dimensional_values')->where('wine_id', $copy->getKey())->count())->toBe(1);
});

/*
 | Deleting
 */

it('deletes the rows with the model', function (string $class): void {
    $wine = wine(['locale:de' => ['name' => 'Saperawi'], 'market:germany' => ['volume' => 750]], class: $class);
    wine(['locale:de' => ['name' => 'Other']], class: $class);

    $method = $class === SoftWine::class ? 'forceDelete' : 'delete';
    reload($wine)->{$method}();

    expect(rows(table($class)))->toBe(['locale:de' => ['name' => 'Other']]);
})->with('wines');

it('keeps the rows on a soft delete', function (): void {
    $wine = wine(['locale:de' => ['name' => 'Saperawi']], class: SoftWine::class);

    $wine->delete();

    expect(rows('soft_wine_dimensional_values'))->toBe(['locale:de' => ['name' => 'Saperawi']])
        ->and(SoftWine::withTrashed()->find($wine->getKey())->name)->toBe('Saperawi');
});

it('keeps the rows when a listener cancels the delete', function (): void {
    $wine = wine(['locale:de' => ['name' => 'Saperawi']]);
    Wine::deleting(fn (): bool => false);

    expect($wine->delete())->toBeFalse()
        ->and(rows())->toBe(['locale:de' => ['name' => 'Saperawi']]);
});

/*
 | Serialization
 */

it('serializes dimensional attributes at the current coordinate', function (): void {
    $wine = reload(wine([
        'locale:de' => ['name' => 'Saperawi'],
        'locale:en|market:default' => ['bottle_name' => 'Saperavi'],
        'market:germany' => ['volume' => 750],
    ], ['abv' => 13.5]));

    expect($wine->toArray())->toMatchArray([
        'name' => 'Saperawi',
        'bottle_name' => 'Saperavi',
        'back_label' => null,
        'volume' => 750,
        'bottle' => null,
    ])->and($wine->toArray())->not->toHaveKey('dimensional_values');

    expect(dimensions()->within(['locale' => 'en', 'market' => 'usa'], fn (): array => $wine->toArray()))
        ->toMatchArray(['name' => null, 'bottle_name' => 'Saperavi', 'volume' => null]);
});

it('respects hidden and visible', function (): void {
    $wine = reload(wine(['locale:de' => ['name' => 'Saperawi']]));

    expect($wine->makeHidden('name')->toArray())->not->toHaveKey('name')
        ->and($wine->setVisible(['id', 'volume'])->toArray())->toHaveKeys(['id', 'volume'])
        ->and($wine->setVisible(['id', 'volume'])->toArray())->not->toHaveKey('bottle_name');
});

it('includes the rows when made visible', function (): void {
    $wine = reload(wine(['locale:de' => ['name' => 'Saperawi']]));
    $wine->name;

    expect($wine->makeVisible('dimensionalValues')->toArray())->toHaveKey('dimensional_values');
});
