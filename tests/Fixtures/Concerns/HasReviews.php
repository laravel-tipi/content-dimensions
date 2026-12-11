<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Tests\Fixtures\Concerns;

use Illuminate\Database\Eloquent\Relations\HasMany;
use Tipi\ContentDimensions\Tests\Fixtures\Models\Note;

/**
 * An extension of the kind packages build on the save lifecycle: reviews
 * added with addReview() are written by the next save(), in its
 * transaction, as rows of the notes table. Records which hooks ran.
 */
trait HasReviews
{
    /**
     * @var list<string>
     */
    public array $pendingReviews = [];

    /**
     * @var list<string>
     */
    public array $hookCalls = [];

    /**
     * @var list<array<string, array<string, mixed>>>
     */
    public array $writtenChanges = [];

    public function addReview(string $body): static
    {
        $this->pendingReviews[] = $body;

        return $this;
    }

    /**
     * @return HasMany<Note, $this>
     */
    public function reviews(): HasMany
    {
        return $this->hasMany(Note::class, 'noteable_id')->where('noteable_type', 'review');
    }

    protected function hasPendingDimensionalExtensionWrites(): bool
    {
        return $this->pendingReviews !== [];
    }

    /**
     * @return list<string>
     */
    protected function dimensionalExtensionSnapshot(): array
    {
        return $this->pendingReviews;
    }

    /**
     * @param  list<string>  $snapshot
     */
    protected function restoreDimensionalExtensions(mixed $snapshot): void
    {
        $this->hookCalls[] = 'restore';
        $this->pendingReviews = $snapshot;
    }

    /**
     * @param  array<string, array<string, mixed>>  $changes
     */
    protected function dimensionalValuesWrittenExtension(array $changes): void
    {
        $this->hookCalls[] = 'written';
        $this->writtenChanges[] = $changes;
    }

    protected function writeDimensionalExtensions(): void
    {
        $this->hookCalls[] = 'write';

        if ($this->pendingReviews === []) {
            return;
        }

        $this->lockDimensionalOwnerOrFail();
        $this->ensureDimensionalConnection(new Note);

        foreach ($this->pendingReviews as $body) {
            Note::query()->create(['noteable_type' => 'review', 'noteable_id' => $this->getKey(), 'coordinate' => '', 'body' => $body]);
        }

        $this->pendingReviews = [];
    }

    protected function reloadDimensionalExtensionsForUpdate(): void
    {
        $this->hookCalls[] = 'reload';
    }

    /**
     * @return list<string>
     */
    protected function dimensionalExtensionRowRelations(): array
    {
        return ['reviews'];
    }
}
