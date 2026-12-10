<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Relations\Concerns;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasOneOrMany;
use Illuminate\Database\Eloquent\Relations\MorphOneOrMany;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Tipi\ContentDimensions\Contracts\DimensionalModel;
use Tipi\ContentDimensions\Coordinate;
use Tipi\ContentDimensions\Support\RankedCandidates;

/**
 * A one-to-one or one-to-many relation (hasOne, hasMany, morphOne,
 * morphMany) whose related rows have a coordinate column: it reads the
 * parent's related rows at the first candidate coordinate that has any,
 * and creates related models at one coordinate.
 *
 * The coordinate is chosen among all the parent's related rows (for morph
 * relations, of the parent's type); constraints added to the relation
 * filter that coordinate's rows.
 *
 * @internal
 *
 * @mixin HasOneOrMany<Model, Model, mixed>
 */
trait RanksRelatedCoordinates
{
    public const string COORDINATE_COLUMN = 'coordinate';

    private string $dimensionalName;

    /**
     * @var array<string, string>|Coordinate
     */
    private array|Coordinate $dimensionalAt = [];

    protected function initializeDimensionalRelation(string $relation): void
    {
        $this->dimensionalName = $relation;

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

        $from = $query->getQuery()->from;
        $this->constrainToCandidates($query->getQuery(), is_string($from) ? $from : null);

        return $query;
    }

    /**
     * Created related models (create, make, save, createMany) are stored at
     * the write coordinate.
     */
    protected function setForeignAttributesForCreate(Model $model)
    {
        parent::setForeignAttributesForCreate($model);

        $model->setAttribute(self::COORDINATE_COLUMN, $this->writeCoordinateKey());
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function forceCreate(array $attributes = [])
    {
        return parent::forceCreate([...$attributes, self::COORDINATE_COLUMN => $this->writeCoordinateKey()]);
    }

    private function writeCoordinateKey(): string
    {
        return $this->dimensionalParent()->getModelDimensions()->relationWriteCoordinate($this->dimensionalName, $this->dimensionalAt)->key();
    }

    /**
     * related.coordinate = the parent's first candidate that has related
     * rows. $table: the related table as the query names it (an alias in
     * self-referencing existence queries).
     */
    private function constrainToCandidates(QueryBuilder $query, ?string $table = null): void
    {
        $candidates = array_map(
            static fn (Coordinate $candidate): string => $candidate->key(),
            $this->dimensionalParent()->getModelDimensions()->relationCandidates($this->dimensionalName, $this->dimensionalAt),
        );
        $parts = $table === null ? false : preg_split('/\s+as\s+/i', $table);
        $table = $parts !== false && isset($parts[1]) ? $parts[1] : $this->related->getTable();
        $column = $table.'.'.self::COORDINATE_COLUMN;

        if (count($candidates) === 1) {
            $query->where($column, $candidates[0]);

            return;
        }

        $alias = 'tipi_ranked_related';
        $ranked = $query->newQuery()
            ->from($this->related->getTable().' as '.$alias)
            ->select($alias.'.'.self::COORDINATE_COLUMN)
            ->whereColumn($alias.'.'.$this->getForeignKeyName(), '=', $table.'.'.$this->getForeignKeyName());

        if ($this instanceof MorphOneOrMany) {
            $morphType = $this->getMorphType();
            $ranked->where($alias.'.'.substr($morphType, (int) strrpos('.'.$morphType, '.')), $this->getMorphClass());
        }

        RankedCandidates::apply($ranked, $alias.'.'.self::COORDINATE_COLUMN, $candidates);
        $ranked->limit(1);

        $query->where($column, '=', $ranked);
    }

    private function dimensionalParent(): DimensionalModel
    {
        /** @var DimensionalModel $parent */
        $parent = $this->parent;

        return $parent;
    }
}
