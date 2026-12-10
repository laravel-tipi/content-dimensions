<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Relations\Concerns;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasOneOrManyThrough;
use Illuminate\Database\Query\Builder as QueryBuilder;
use InvalidArgumentException;
use Tipi\ContentDimensions\Contracts\DimensionalModel;
use Tipi\ContentDimensions\Coordinate;
use Tipi\ContentDimensions\Support\RankedCandidates;

/**
 * A has-one-through or has-many-through relation whose far table (the
 * related models) or intermediate table has a coordinate column: it reads
 * the far parent's related rows at the first candidate coordinate that
 * has any. Read-only, like Eloquent's through relations.
 *
 * @internal
 *
 * @mixin HasOneOrManyThrough<Model, Model, Model, mixed>
 */
trait RanksThroughCoordinates
{
    public const string COORDINATE_COLUMN = 'coordinate';

    private string $dimensionalName;

    /**
     * "far" or "through": the table with the coordinate column.
     */
    private string $coordinateOn;

    /**
     * @var array<string, string>|Coordinate
     */
    private array|Coordinate $dimensionalAt = [];

    protected function initializeDimensionalRelation(string $relation, string $coordinateOn): void
    {
        if (! in_array($coordinateOn, ['far', 'through'], true)) {
            throw new InvalidArgumentException("The coordinate of a through relation is on the \"far\" or the \"through\" table, [{$coordinateOn}] given.");
        }

        $this->dimensionalName = $relation;
        $this->coordinateOn = $coordinateOn;

        $this->query->getQuery()->beforeQuery(function (QueryBuilder $query): void {
            $this->constrainToCandidates($query);
        });
    }

    public function getDimensionalName(): string
    {
        return $this->dimensionalName;
    }

    public function variesByAttribute(): bool
    {
        return false;
    }

    public function getReadCoordinate(): Coordinate
    {
        return $this->dimensionalParent()->getModelDimensions()->relationCoordinate($this->dimensionalName, $this->dimensionalAt);
    }

    public function at(array|Coordinate $at): static
    {
        $this->dimensionalAt = $at;

        return $this;
    }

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
     * {coordinate table}.coordinate = the far parent's first candidate that
     * has rows (through the intermediate table, for the far table).
     */
    private function constrainToCandidates(QueryBuilder $query): void
    {
        $candidates = array_map(
            static fn (Coordinate $candidate): string => $candidate->key(),
            $this->dimensionalParent()->getModelDimensions()->relationCandidates($this->dimensionalName, $this->dimensionalAt),
        );
        $through = $this->throughParent->getTable();
        $far = $this->related->getTable();
        $column = ($this->coordinateOn === 'far' ? $far : $through).'.'.self::COORDINATE_COLUMN;

        if (count($candidates) === 1) {
            $query->where($column, $candidates[0]);

            return;
        }

        $ranked = $query->newQuery();

        if ($this->coordinateOn === 'far') {
            $ranked->from($far.' as tipi_ranked_far')
                ->join($through.' as tipi_ranked_through', 'tipi_ranked_through.'.$this->secondLocalKey, '=', 'tipi_ranked_far.'.$this->secondKey)
                ->select('tipi_ranked_far.'.self::COORDINATE_COLUMN);
            $rankedColumn = 'tipi_ranked_far.'.self::COORDINATE_COLUMN;
        } else {
            $ranked->from($through.' as tipi_ranked_through')->select('tipi_ranked_through.'.self::COORDINATE_COLUMN);
            $rankedColumn = 'tipi_ranked_through.'.self::COORDINATE_COLUMN;
        }

        $ranked->whereColumn('tipi_ranked_through.'.$this->firstKey, '=', $through.'.'.$this->firstKey);

        RankedCandidates::apply($ranked, $rankedColumn, $candidates);
        $ranked->limit(1);

        $query->where($column, '=', $ranked);
    }

    private function dimensionalParent(): DimensionalModel
    {
        /** @var DimensionalModel $parent */
        $parent = $this->farParent;

        return $parent;
    }
}
