<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Tipi\ContentDimensions\Tests\Fixtures\Models\SharedWine;

/*
 | php artisan content-dimensions:prune-orphans deletes shared values whose
 | model was deleted without Eloquent.
 */

it('deletes the values of models that no longer exist', function (): void {
    $kept = wine(['locale:en' => ['name' => 'Kept']], class: SharedWine::class);
    $gone = wine(['locale:en' => ['name' => 'Gone'], 'market:default' => ['volume' => 750]], class: SharedWine::class);

    DB::table('shared_wines')->where('id', $gone->getKey())->delete();

    $this->artisan('content-dimensions:prune-orphans', ['--pretend' => true])->expectsOutputToContain('Found 2 orphaned values')->assertSuccessful();
    expect(DB::table('dimensional_values')->count())->toBe(3);

    $this->artisan('content-dimensions:prune-orphans')->expectsOutputToContain('Deleted 2 orphaned values')->assertSuccessful();

    expect(DB::table('dimensional_values')->pluck('owner_id')->all())->toBe([$kept->getKey()]);
});

it('skips owner types without a model class', function (): void {
    DB::table('dimensional_values')->insert(['owner_type' => 'removed-model', 'owner_id' => 1, 'attribute' => 'name', 'coordinate' => 'locale:en', 'value' => '"x"']);

    $this->artisan('content-dimensions:prune-orphans')->expectsOutputToContain('no model class')->assertSuccessful();

    expect(DB::table('dimensional_values')->count())->toBe(1);
});
