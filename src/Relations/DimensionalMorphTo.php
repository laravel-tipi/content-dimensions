<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Relations;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use LogicException;
use Tipi\ContentDimensions\Contracts\DimensionalModel;
use Tipi\ContentDimensions\Coordinate;

/**
 * A polymorphic belongs-to relation whose type and key are dimensional
 * attributes (sponsor_type and sponsor_id varying by market). Built by
 * HasDimensions::dimensionalMorphTo().
 *
 * associate() and dissociate() write the type and the key together, at
 * the coordinate given with at(), so both are always read from the same
 * coordinate. Relation existence queries (whereHasMorph) are not
 * supported.
 *
 * @template TRelatedModel of Model
 * @template TDeclaringModel of Model
 *
 * @extends MorphTo<TRelatedModel, TDeclaringModel>
 */
class DimensionalMorphTo extends MorphTo implements DimensionalRelation
{
    /**
     * @var array<string, string>|Coordinate
     */
    private array|Coordinate $dimensionalAt = [];

    public function getDimensionalName(): string
    {
        return $this->foreignKey;
    }

    public function variesByAttribute(): bool
    {
        return true;
    }

    public function getReadCoordinate(): Coordinate
    {
        return $this->dimensionalParent()->getModelDimensions()->coordinate($this->foreignKey, $this->dimensionalAt);
    }

    /**
     * The coordinate associate() and dissociate() write at.
     */
    public function at(array|Coordinate $at): static
    {
        $this->dimensionalAt = $at;

        return $this;
    }

    public function getEager()
    {
        $models = parent::getEager();

        foreach ($this->models as $model) {
            if ($model instanceof DimensionalModel) {
                $model->rememberDimensionalRelation($this->relationName, $this);
            }
        }

        return $models;
    }

    /**
     * @param  TRelatedModel|null  $model
     * @return TDeclaringModel
     */
    public function associate($model)
    {
        $key = null;

        if ($model instanceof Model) {
            $key = $model->{$this->ownerKey && $model->{$this->ownerKey} ? $this->ownerKey : $model->getKeyName()};
        }

        $this->dimensionalParent()
            ->setDimensionalValue($this->foreignKey, $this->dimensionalAt, $key)
            ->setDimensionalValue($this->morphType, $this->dimensionalAt, $model instanceof Model ? $model->getMorphClass() : null);

        return $this->parent->unsetRelation($this->relationName);
    }

    /**
     * @return TDeclaringModel
     */
    public function dissociate()
    {
        return $this->associate(null);
    }

    public function getRelationExistenceQuery(Builder $query, Builder $parentQuery, $columns = ['*'])
    {
        throw new LogicException("Querying the existence of dimensional morph-to relation [{$this->relationName}] is not supported.");
    }

    private function dimensionalParent(): DimensionalModel
    {
        /** @var DimensionalModel $parent */
        $parent = $this->parent;

        return $parent;
    }
}
