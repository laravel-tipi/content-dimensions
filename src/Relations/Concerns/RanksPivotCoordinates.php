<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Relations\Concerns;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\MorphToMany;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Collection;
use Tipi\ContentDimensions\Contracts\DimensionalModel;
use Tipi\ContentDimensions\Coordinate;
use Tipi\ContentDimensions\Support\RankedCandidates;

/**
 * A many-to-many relation whose pivot rows have a coordinate column: it
 * reads the pivot rows at the first candidate coordinate that has any for
 * the parent (with the relation's pivot constraints: images() and videos()
 * fall back separately), and writes at one coordinate.
 *
 * The constraint is added when the query runs (a "before query" callback),
 * so pivot constraints added after the relation was built apply to it;
 * relation existence queries (whereHas, withCount) get it directly.
 *
 * @internal
 *
 * @mixin BelongsToMany<Model, Model>
 */
trait RanksPivotCoordinates
{
    public const string COORDINATE_COLUMN = 'coordinate';

    /**
     * @var array<string, string>|Coordinate
     */
    private array|Coordinate $dimensionalAt = [];

    /**
     * Whether sync([]) marks a coordinate explicitly empty.
     */
    private bool $emptyMarkers = false;

    /**
     * Rank the pivot rows when the relation's own query runs. Called once
     * the relation is built.
     */
    protected function initializeDimensionalPivot(): void
    {
        $this->query->getQuery()->beforeQuery(function (QueryBuilder $query): void {
            $this->constrainToCandidates($query);
        });
    }

    public function getDimensionalName(): string
    {
        return $this->relationName;
    }

    public function variesByAttribute(): bool
    {
        return false;
    }

    public function getReadCoordinate(): Coordinate
    {
        return $this->dimensionalParent()->getModelDimensions()->relationCoordinate($this->relationName, $this->dimensionalAt);
    }

    public function at(array|Coordinate $at): static
    {
        $this->dimensionalAt = $at;

        return $this;
    }

    /**
     * Let sync([]) mark the write coordinate explicitly empty, so reads
     * there find no related rows instead of falling back: a pivot row
     * whose related key is NULL (the column must be nullable). Attaching
     * at the coordinate removes the mark; inherit() removes rows and mark,
     * so the coordinate falls back again.
     */
    public function withEmptyMarkers(): static
    {
        $this->emptyMarkers = true;

        return $this;
    }

    /**
     * Remove the related rows and the empty mark at the write coordinate:
     * reads there fall back again.
     */
    public function inherit(): int
    {
        return $this->newPivotQuery()->delete();
    }

    /**
     * Copy the pivot rows (and an empty mark) stored exactly at another
     * coordinate to the write coordinate: start Austria's media from
     * Germany's. The relation's pivot constraints apply, so images()
     * copies only images. Unless $overwrite, a coordinate that has rows
     * already is left as it is.
     *
     *     $wine->media()->at(['market' => 'austria'])->copyFrom(['market' => 'germany']);
     *
     * @param  array<string, string>|Coordinate  $from  Values of the relation's dimensions; the context fills the rest.
     * @return int The rows copied.
     */
    public function copyFrom(array|Coordinate $from, bool $overwrite = false): int
    {
        $source = $this->dimensionalParent()->getModelDimensions()->relationCoordinate($this->relationName, $from)->key();
        $target = $this->writeCoordinateKey();

        if ($source === $target) {
            return 0;
        }

        if ($this->newPivotQuery()->exists()) {
            if (! $overwrite) {
                return 0;
            }

            $this->inherit();
        }

        $rows = [];

        foreach (parent::newPivotQuery()->where($this->qualifyPivotColumn(self::COORDINATE_COLUMN), $source)->get() as $row) {
            // A pivot model's own key is the database's to assign.
            $row = array_diff_key((array) $row, ['id' => true]);
            $rows[] = [...$row, self::COORDINATE_COLUMN => $target];
        }

        if ($rows !== []) {
            $this->newPivotStatement()->insert($rows);
        }

        return count($rows);
    }

    /**
     * The coordinate keys the parent has pivot rows (or empty marks) at,
     * the relation's pivot constraints applied.
     *
     * @return list<string>
     *
     * @internal Used by inheritDimensionalValues().
     */
    public function storedCoordinateKeys(): array
    {
        return array_values(array_map(strval(...), parent::newPivotQuery()->distinct()->pluck(self::COORDINATE_COLUMN)->all()));
    }

    /**
     * @param  Collection<array-key, mixed>|Model|array<array-key, mixed>|int|string  $ids
     * @param  bool  $detaching
     * @return array{attached: array<mixed>, detached: array<mixed>, updated: array<mixed>}
     */
    public function sync($ids, $detaching = true)
    {
        if (! $this->emptyMarkers) {
            return parent::sync($ids, $detaching);
        }

        if ($this->parseIds($ids) === []) {
            if (! $detaching) {
                // Nothing to attach and nothing to detach: the mark stays.
                return ['attached' => [], 'detached' => [], 'updated' => []];
            }

            $this->forgetEmptyMarker();
            $detached = $this->newPivotQuery()->pluck($this->relatedPivotKey)->all();

            $this->newPivotQuery()->delete();
            $this->newPivotStatement()->insert($this->emptyMarkerRecord());

            return ['attached' => [], 'detached' => $detached, 'updated' => []];
        }

        $this->forgetEmptyMarker();

        return parent::sync($ids, $detaching);
    }

    /**
     * @param  mixed  $ids
     * @param  array<string, mixed>  $attributes
     * @param  bool  $touch
     */
    public function attach($ids, array $attributes = [], $touch = true)
    {
        if ($this->emptyMarkers) {
            $this->forgetEmptyMarker();
        }

        parent::attach($ids, $attributes, $touch);
    }

    /**
     * The models remember the coordinate their relation was read at: a
     * read at another coordinate loads it again.
     */
    public function match(array $models, EloquentCollection $results, $relation)
    {
        $models = parent::match($models, $results, $relation);

        foreach ($models as $model) {
            if ($model instanceof DimensionalModel) {
                $model->rememberDimensionalRelation($relation, $this);
            }
        }

        return $models;
    }

    public function getRelationExistenceQuery(Builder $query, Builder $parentQuery, $columns = ['*'])
    {
        $query = parent::getRelationExistenceQuery($query, $parentQuery, $columns);

        $this->constrainToCandidates($query->getQuery());

        return $query;
    }

    /**
     * Writes (attach, detach, sync, toggle, updateExistingPivot) see and
     * change only the pivot rows at the write coordinate.
     */
    public function newPivotQuery()
    {
        return parent::newPivotQuery()->where($this->qualifyPivotColumn(self::COORDINATE_COLUMN), $this->writeCoordinateKey());
    }

    /**
     * @param  int|string|null  $id  Null for an empty marker.
     * @param  bool  $timed
     * @return array<string, mixed>
     */
    protected function baseAttachRecord($id, $timed)
    {
        return [...parent::baseAttachRecord($id, $timed), self::COORDINATE_COLUMN => $this->writeCoordinateKey()];
    }

    private function forgetEmptyMarker(): void
    {
        $this->newPivotQuery()->whereNull($this->getQualifiedRelatedPivotKeyName())->delete();
    }

    /**
     * The mark's pivot row: the related key NULL, the relation's pivot
     * values and equality constraints (so images() can be empty while
     * videos() falls back).
     *
     * @return array<string, mixed>
     */
    private function emptyMarkerRecord(): array
    {
        $record = $this->baseAttachRecord(null, $this->hasPivotColumn($this->createdAt()));

        foreach ($this->pivotWheres as $arguments) {
            $column = $arguments[0];

            if (is_string($column) && (count($arguments) === 2 || (($arguments[1] ?? null) === '=' && count($arguments) >= 3))) {
                $record[str_replace($this->table.'.', '', $column)] = count($arguments) === 2 ? $arguments[1] : $arguments[2];
            }
        }

        return $record;
    }

    /**
     * The write coordinate: the values given with at(), the current values
     * for the rest, if the relation's dimensions allow implicit writes.
     */
    private function writeCoordinateKey(): string
    {
        return $this->dimensionalParent()->getModelDimensions()->relationWriteCoordinate($this->relationName, $this->dimensionalAt)->key();
    }

    /**
     * pivot.coordinate = the parent's first candidate that has pivot rows
     * matching the relation's pivot constraints.
     */
    private function constrainToCandidates(QueryBuilder $query): void
    {
        $candidates = array_map(
            static fn (Coordinate $candidate): string => $candidate->key(),
            $this->dimensionalParent()->getModelDimensions()->relationCandidates($this->relationName, $this->dimensionalAt),
        );
        $column = $this->qualifyPivotColumn(self::COORDINATE_COLUMN);

        if (count($candidates) === 1) {
            $query->where($column, $candidates[0]);

            return;
        }

        $alias = 'tipi_ranked_pivot';
        $ranked = $query->newQuery()
            ->from($this->table.' as '.$alias)
            ->select($alias.'.'.self::COORDINATE_COLUMN)
            ->whereColumn($alias.'.'.$this->foreignPivotKey, '=', $this->getQualifiedForeignPivotKeyName());

        if ($this instanceof MorphToMany) {
            $ranked->where($alias.'.'.$this->getMorphType(), $this->getMorphClass());
        }

        foreach ($this->pivotWheres as $arguments) {
            $ranked->where($this->aliasPivotColumn($arguments[0], $alias), ...array_slice($arguments, 1));
        }

        foreach ($this->pivotWhereIns as $arguments) {
            $ranked->whereIn($this->aliasPivotColumn($arguments[0], $alias), ...array_slice($arguments, 1));
        }

        foreach ($this->pivotWhereBetweens as $arguments) {
            $ranked->whereBetween($this->aliasPivotColumn($arguments[0], $alias), ...array_slice($arguments, 1));
        }

        foreach ($this->pivotWhereNulls as $arguments) {
            $ranked->whereNull($this->aliasPivotColumn($arguments[0], $alias), ...array_slice($arguments, 1));
        }

        RankedCandidates::apply($ranked, $alias.'.'.self::COORDINATE_COLUMN, $candidates);
        $ranked->limit(1);

        $query->where($column, '=', $ranked);
    }

    private function aliasPivotColumn(mixed $column, string $alias): mixed
    {
        if (! is_string($column)) {
            return $column;
        }

        $prefix = $this->table.'.';

        return $alias.'.'.(str_starts_with($column, $prefix) ? substr($column, strlen($prefix)) : $column);
    }

    private function dimensionalParent(): DimensionalModel
    {
        /** @var DimensionalModel $parent */
        $parent = $this->parent;

        return $parent;
    }
}
