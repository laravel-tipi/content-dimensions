<?php

declare(strict_types=1);

use Tipi\ContentDimensions\Tests\Fixtures\Models\Note;
use Tipi\ContentDimensions\Tests\Fixtures\Models\ReviewedWine;

/*
 | Extension hooks: packages built on this one write rows of their own in
 | the save's transaction, reload them in the lock, restore them after a
 | failure and delete them with the model.
 */

function reviewed(array $values = ['locale:en' => ['name' => 'Saperavi']]): ReviewedWine
{
    /** @var ReviewedWine */
    return wine($values, class: ReviewedWine::class);
}

/**
 * @return list<string>
 */
function reviewBodies(ReviewedWine $wine): array
{
    return $wine->reviews()->orderBy('id')->pluck('body')->all();
}

it('writes pending extension rows in the save, even when nothing else changed', function (): void {
    $wine = reviewed();
    $wine->hookCalls = [];

    $wine->addReview('Dry, dark fruit')->save();

    expect(reviewBodies($wine))->toBe(['Dry, dark fruit'])
        ->and($wine->pendingReviews)->toBe([])
        ->and($wine->hookCalls)->toBe(['write']);
});

it('tells the extension what values were written, before "created" listeners', function (): void {
    $calls = [];
    ReviewedWine::created(static function (ReviewedWine $wine) use (&$calls): void {
        $calls = $wine->hookCalls;
    });

    $wine = reviewed(['locale:en' => ['name' => 'Saperavi'], 'market:default' => ['volume' => 750]]);

    expect($calls)->toBe(['written'])
        ->and($wine->hookCalls)->toBe(['written', 'write'])
        ->and($wine->writtenChanges)->toBe([['locale:en' => ['name' => 'Saperavi'], 'market:default' => ['volume' => 750]]]);

    ReviewedWine::flushEventListeners();
});

it('restores pending extension work when the save fails', function (): void {
    $wine = reviewed();
    $wine->addReview('Dry');

    ReviewedWine::saved(static function (): void {
        throw new RuntimeException('failed');
    });

    expect(fn () => $wine->save())->toThrow(RuntimeException::class)
        ->and(reviewBodies($wine))->toBe([])
        ->and($wine->pendingReviews)->toBe(['Dry'])
        ->and($wine->hookCalls)->toContain('restore');

    ReviewedWine::flushEventListeners();
    $wine->save();

    expect(reviewBodies($wine))->toBe(['Dry']);
});

it('reloads extensions in the lock, and refuses to lock with pending work', function (): void {
    $wine = reviewed();

    $wine->addReview('Dry');
    expect(fn () => $wine->lockDimensionalValuesForUpdate(static fn () => null))->toThrow(LogicException::class);
    $wine->save();

    $wine->hookCalls = [];
    $wine->lockDimensionalValuesForUpdate(static function (ReviewedWine $wine): void {
        $wine->addReview('Fresh');
    });

    expect($wine->hookCalls)->toBe(['reload', 'write'])
        ->and(reviewBodies($wine))->toBe(['Dry', 'Fresh']);
});

it('discards the lock\'s extension work when its callback fails', function (): void {
    $wine = reviewed();

    expect(fn () => $wine->lockDimensionalValuesForUpdate(static function (ReviewedWine $wine): void {
        $wine->addReview('Fresh');

        throw new RuntimeException('failed');
    }))->toThrow(RuntimeException::class)
        ->and($wine->pendingReviews)->toBe([])
        ->and(reviewBodies($wine))->toBe([]);
});

it('deletes extension rows with the model and leaves them out of replicas', function (): void {
    $wine = reviewed();
    $wine->addReview('Dry')->save();
    $wine->load('reviews');

    expect($wine->replicate()->relationLoaded('reviews'))->toBeFalse();

    $wine->delete();

    expect(Note::query()->where('noteable_type', 'review')->count())->toBe(0);
});
