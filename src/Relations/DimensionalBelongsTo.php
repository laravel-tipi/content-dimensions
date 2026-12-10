<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Relations;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Tipi\ContentDimensions\Contracts\DimensionalModel;
use Tipi\ContentDimensions\Coordinate;

/**
 * A belongs-to relation whose foreign key is a dimensional attribute
 * (importer_id varying by market): it relates to the model the key read
 * at the coordinate names, with fallback. Built by
 * HasDimensions::dimensionalBelongsTo().
 *
 * associate() and dissociate() write the key at the coordinate given with
 * at() (the current values filling the rest, as the key's dimensions
 * allow).
 *
 * @template TRelatedModel of Model
 * @template TDeclaringModel of Model
 *
 * @extends BelongsTo<TRelatedModel, TDeclaringModel>
 */
class DimensionalBelongsTo extends BelongsTo implements DimensionalRelation
{
    /**
     * @var array<string, string>|Coordinate
     */
    private array|Coordinate $dimensionalAt = [];

    /**
     * The key is read when the query runs, so at() applies.
     */
    public function addConstraints()
    {
        if (static::$constraints) {
            $this->query->getQuery()->beforeQuery(function (QueryBuilder $query): void {
                $query->where($this->getQualifiedOwnerKeyName(), '=', $this->getForeignKeyFrom($this->child));
            });
        }
    }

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
        return $this->dimensionalChild()->getModelDimensions()->coordinate($this->foreignKey, $this->dimensionalAt);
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

    /**
     * @param  TRelatedModel|int|string|null  $model
     * @return TDeclaringModel
     */
    public function associate($model)
    {
        $ownerKey = $model instanceof Model ? $model->getAttribute($this->ownerKey) : $model;

        $this->dimensionalChild()->setDimensionalValue($this->foreignKey, $this->dimensionalAt, $ownerKey);

        // Loaded again at the coordinate it is read at.
        return $this->child->unsetRelation($this->relationName);
    }

    /**
     * @return TDeclaringModel
     */
    public function dissociate()
    {
        $this->dimensionalChild()->setDimensionalValue($this->foreignKey, $this->dimensionalAt, null);

        return $this->child->unsetRelation($this->relationName);
    }

    /**
     * The related key equals the foreign key's value at the current
     * coordinate, with fallback.
     */
    public function getRelationExistenceQuery(Builder $query, Builder $parentQuery, $columns = ['*'])
    {
        $table = $query->getModel()->getTable();

        if ($parentQuery->getQuery()->from == $query->getQuery()->from) {
            $query->from($table.' as '.$table = $this->getRelationCountHash());
            $query->getModel()->setTable($table);
        }

        $integer = $this->ownerKey === $this->related->getKeyName() && in_array($this->related->getKeyType(), ['int', 'integer'], true);
        [$value, $bindings] = $this->dimensionalChild()->dimensionalKeyExpression($parentQuery, $this->foreignKey, $integer);

        return $query->select($columns)->whereRaw($query->getQuery()->getGrammar()->wrap($table.'.'.$this->ownerKey)." = {$value}", $bindings);
    }

    /**
     * The key read at the coordinate, with fallback.
     */
    protected function getForeignKeyFrom(Model $model)
    {
        $key = $model instanceof DimensionalModel
            ? $model->getDimensionalValue($this->foreignKey, $this->dimensionalAt, true)
            : $model->{$this->foreignKey};

        return $key instanceof \BackedEnum ? $key->value : $key;
    }

    private function dimensionalChild(): DimensionalModel
    {
        /** @var DimensionalModel $child */
        $child = $this->child;

        return $child;
    }
}
