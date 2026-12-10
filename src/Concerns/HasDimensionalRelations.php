<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Concerns;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Str;
use Tipi\ContentDimensions\Exceptions\InvalidDimensionalModelException;
use Tipi\ContentDimensions\Relations\DimensionalBelongsTo;
use Tipi\ContentDimensions\Relations\DimensionalBelongsToMany;
use Tipi\ContentDimensions\Relations\DimensionalHasMany;
use Tipi\ContentDimensions\Relations\DimensionalHasManyThrough;
use Tipi\ContentDimensions\Relations\DimensionalHasOne;
use Tipi\ContentDimensions\Relations\DimensionalHasOneThrough;
use Tipi\ContentDimensions\Relations\DimensionalMorphMany;
use Tipi\ContentDimensions\Relations\DimensionalMorphOne;
use Tipi\ContentDimensions\Relations\DimensionalMorphTo;
use Tipi\ContentDimensions\Relations\DimensionalMorphToMany;
use Tipi\ContentDimensions\Relations\DimensionalRelation;

/**
 * Dimensional relations: declared like dimensional attributes (by the
 * relation method's name), built with the dimensional*() counterparts of
 * Eloquent's relation methods.
 *
 *     #[Dimensional('market', ['media'])]
 *     class Wine extends Model implements DimensionalModel
 *     {
 *         public function media(): BelongsToMany
 *         {
 *             return $this->dimensionalBelongsToMany(Media::class);
 *         }
 *     }
 *
 * A loaded dimensional relation is what was read at the coordinate it was
 * loaded at; read at another coordinate (within() other values), it is
 * loaded again, lazily (Model::preventLazyLoading() reports it).
 *
 * @mixin Model
 *
 * @internal Used by HasDimensions.
 */
trait HasDimensionalRelations
{
    /**
     * Loaded dimensional relations: relation key => [declared relation or
     * foreign key attribute, whether it is an attribute, coordinate key it
     * was read at].
     *
     * @var array<string, array{0: string, 1: bool, 2: string}>
     */
    private array $dimensionalRelationCoordinates = [];

    /**
     * The relation the next dimensional*() call builds.
     */
    private ?string $buildingDimensionalRelation = null;

    /**
     * The table holding the coordinate of the through relation being built.
     */
    private string $buildingCoordinateOn = 'far';

    /**
     * A many-to-many relation whose pivot table has a "coordinate" column
     * (part of its unique key). Arguments as belongsToMany(); the relation
     * name is the calling method's.
     *
     * @template TRelatedModel of Model
     *
     * @param  class-string<TRelatedModel>  $related
     * @return DimensionalBelongsToMany<TRelatedModel, $this>
     */
    public function dimensionalBelongsToMany(
        $related,
        $table = null,
        $foreignPivotKey = null,
        $relatedPivotKey = null,
        $parentKey = null,
        $relatedKey = null,
        $relation = null,
    ): DimensionalBelongsToMany {
        $relation ??= debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 2)[1]['function'];

        /** @var DimensionalBelongsToMany<TRelatedModel, $this> */
        return $this->buildDimensionalRelation($relation, fn (): Relation => $this->belongsToMany($related, $table, $foreignPivotKey, $relatedPivotKey, $parentKey, $relatedKey, $relation));
    }

    /**
     * A polymorphic many-to-many relation whose pivot table has a
     * "coordinate" column. Arguments as morphToMany().
     *
     * @template TRelatedModel of Model
     *
     * @param  class-string<TRelatedModel>  $related
     * @return DimensionalMorphToMany<TRelatedModel, $this>
     */
    public function dimensionalMorphToMany(
        $related,
        $name,
        $table = null,
        $foreignPivotKey = null,
        $relatedPivotKey = null,
        $parentKey = null,
        $relatedKey = null,
        $relation = null,
        $inverse = false,
    ): DimensionalMorphToMany {
        $relation ??= debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 2)[1]['function'];

        /** @var DimensionalMorphToMany<TRelatedModel, $this> */
        return $this->buildDimensionalRelation($relation, fn (): Relation => $this->morphToMany($related, $name, $table, $foreignPivotKey, $relatedPivotKey, $parentKey, $relatedKey, $relation, $inverse));
    }

    /**
     * The inverse of a dimensional polymorphic many-to-many relation.
     * Arguments as morphedByMany().
     *
     * @template TRelatedModel of Model
     *
     * @param  class-string<TRelatedModel>  $related
     * @return DimensionalMorphToMany<TRelatedModel, $this>
     */
    public function dimensionalMorphedByMany(
        $related,
        $name,
        $table = null,
        $foreignPivotKey = null,
        $relatedPivotKey = null,
        $parentKey = null,
        $relatedKey = null,
        $relation = null,
    ): DimensionalMorphToMany {
        $relation ??= debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 2)[1]['function'];

        /** @var DimensionalMorphToMany<TRelatedModel, $this> */
        return $this->buildDimensionalRelation($relation, fn (): Relation => $this->morphedByMany($related, $name, $table, $foreignPivotKey, $relatedPivotKey, $parentKey, $relatedKey, $relation));
    }

    /**
     * A belongs-to relation whose foreign key is a dimensional attribute
     * (declare the key, e.g. importer_id; the relation needs no
     * declaration of its own). Arguments as belongsTo().
     *
     * @template TRelatedModel of Model
     *
     * @param  class-string<TRelatedModel>  $related
     * @return DimensionalBelongsTo<TRelatedModel, $this>
     */
    public function dimensionalBelongsTo($related, $foreignKey = null, $ownerKey = null, $relation = null): DimensionalBelongsTo
    {
        $relation ??= debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 2)[1]['function'];
        $foreignKey ??= Str::snake($relation).'_'.$this->newRelatedInstance($related)->getKeyName();

        if (! $this->isDimensionalAttribute($foreignKey)) {
            throw InvalidDimensionalModelException::relationMismatch(static::class, $relation, "its foreign key [{$foreignKey}] is not a dimensional attribute: declare it with #[Dimensional]");
        }

        $this->buildingDimensionalRelation = $relation;

        try {
            /** @var DimensionalBelongsTo<TRelatedModel, $this> */
            return $this->belongsTo($related, $foreignKey, $ownerKey, $relation);
        } finally {
            $this->buildingDimensionalRelation = null;
        }
    }

    /**
     * A one-to-one relation whose related table has a "coordinate" column.
     * Arguments as hasOne().
     *
     * @template TRelatedModel of Model
     *
     * @param  class-string<TRelatedModel>  $related
     * @return DimensionalHasOne<TRelatedModel, $this>
     */
    public function dimensionalHasOne($related, $foreignKey = null, $localKey = null, ?string $relation = null): DimensionalHasOne
    {
        $relation ??= debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 2)[1]['function'];

        /** @var DimensionalHasOne<TRelatedModel, $this> */
        return $this->buildDimensionalRelation($relation, fn (): Relation => $this->hasOne($related, $foreignKey, $localKey));
    }

    /**
     * A one-to-many relation whose related table has a "coordinate"
     * column. Arguments as hasMany().
     *
     * @template TRelatedModel of Model
     *
     * @param  class-string<TRelatedModel>  $related
     * @return DimensionalHasMany<TRelatedModel, $this>
     */
    public function dimensionalHasMany($related, $foreignKey = null, $localKey = null, ?string $relation = null): DimensionalHasMany
    {
        $relation ??= debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 2)[1]['function'];

        /** @var DimensionalHasMany<TRelatedModel, $this> */
        return $this->buildDimensionalRelation($relation, fn (): Relation => $this->hasMany($related, $foreignKey, $localKey));
    }

    /**
     * A polymorphic one-to-one relation whose related table has a
     * "coordinate" column. Arguments as morphOne().
     *
     * @template TRelatedModel of Model
     *
     * @param  class-string<TRelatedModel>  $related
     * @return DimensionalMorphOne<TRelatedModel, $this>
     */
    public function dimensionalMorphOne($related, $name, $type = null, $id = null, $localKey = null, ?string $relation = null): DimensionalMorphOne
    {
        $relation ??= debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 2)[1]['function'];

        /** @var DimensionalMorphOne<TRelatedModel, $this> */
        return $this->buildDimensionalRelation($relation, fn (): Relation => $this->morphOne($related, $name, $type, $id, $localKey));
    }

    /**
     * A polymorphic one-to-many relation whose related table has a
     * "coordinate" column. Arguments as morphMany().
     *
     * @template TRelatedModel of Model
     *
     * @param  class-string<TRelatedModel>  $related
     * @return DimensionalMorphMany<TRelatedModel, $this>
     */
    public function dimensionalMorphMany($related, $name, $type = null, $id = null, $localKey = null, ?string $relation = null): DimensionalMorphMany
    {
        $relation ??= debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 2)[1]['function'];

        /** @var DimensionalMorphMany<TRelatedModel, $this> */
        return $this->buildDimensionalRelation($relation, fn (): Relation => $this->morphMany($related, $name, $type, $id, $localKey));
    }

    /**
     * A polymorphic belongs-to relation whose type and key are dimensional
     * attributes with the same dimensions (declare them, e.g. sponsor_type
     * and sponsor_id). Arguments as morphTo().
     *
     * @return DimensionalMorphTo<Model, $this>
     */
    public function dimensionalMorphTo($name = null, $type = null, $id = null, $ownerKey = null): DimensionalMorphTo
    {
        $name ??= debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 2)[1]['function'];
        [$type, $id] = $this->getMorphs(Str::snake($name), $type, $id);
        $dimensions = $this->getModelDimensions();

        foreach ([$type, $id] as $attribute) {
            if (! $dimensions->isDimensional($attribute)) {
                throw InvalidDimensionalModelException::relationMismatch(static::class, $name, "its morph column [{$attribute}] is not a dimensional attribute: declare it with #[Dimensional]");
            }
        }

        if ($dimensions->dimensionsOf($type) !== $dimensions->dimensionsOf($id)) {
            throw InvalidDimensionalModelException::relationMismatch(static::class, $name, "[{$type}] and [{$id}] must vary by the same dimensions");
        }

        $class = $this->getDimensionalValue($type, [], true);
        $this->buildingDimensionalRelation = $name;

        try {
            /** @var DimensionalMorphTo<Model, $this> */
            return $class === null || $class === ''
                ? $this->morphEagerTo($name, $type, $id, $ownerKey)
                : $this->morphInstanceTo($class, $name, $type, $id, $ownerKey);
        } finally {
            $this->buildingDimensionalRelation = null;
        }
    }

    /**
     * A has-many-through relation whose far table ($coordinateOn "far") or
     * intermediate table ("through") has a "coordinate" column. Arguments
     * as hasManyThrough().
     *
     * @template TRelatedModel of Model
     * @template TIntermediateModel of Model
     *
     * @param  class-string<TRelatedModel>  $related
     * @param  class-string<TIntermediateModel>  $through
     * @return DimensionalHasManyThrough<TRelatedModel, TIntermediateModel, $this>
     */
    public function dimensionalHasManyThrough($related, $through, $firstKey = null, $secondKey = null, $localKey = null, $secondLocalKey = null, string $coordinateOn = 'far', ?string $relation = null): DimensionalHasManyThrough
    {
        $relation ??= debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 2)[1]['function'];
        $this->buildingCoordinateOn = $coordinateOn;

        /** @var DimensionalHasManyThrough<TRelatedModel, TIntermediateModel, $this> */
        return $this->buildDimensionalRelation($relation, fn (): Relation => $this->hasManyThrough($related, $through, $firstKey, $secondKey, $localKey, $secondLocalKey));
    }

    /**
     * A has-one-through relation whose far or intermediate table has a
     * "coordinate" column. Arguments as hasOneThrough().
     *
     * @template TRelatedModel of Model
     * @template TIntermediateModel of Model
     *
     * @param  class-string<TRelatedModel>  $related
     * @param  class-string<TIntermediateModel>  $through
     * @return DimensionalHasOneThrough<TRelatedModel, TIntermediateModel, $this>
     */
    public function dimensionalHasOneThrough($related, $through, $firstKey = null, $secondKey = null, $localKey = null, $secondLocalKey = null, string $coordinateOn = 'far', ?string $relation = null): DimensionalHasOneThrough
    {
        $relation ??= debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 2)[1]['function'];
        $this->buildingCoordinateOn = $coordinateOn;

        /** @var DimensionalHasOneThrough<TRelatedModel, TIntermediateModel, $this> */
        return $this->buildDimensionalRelation($relation, fn (): Relation => $this->hasOneThrough($related, $through, $firstKey, $secondKey, $localKey, $secondLocalKey));
    }

    /**
     * @internal Called by dimensional relations when they load.
     */
    public function rememberDimensionalRelation(string $key, DimensionalRelation $relation): void
    {
        $this->dimensionalRelationCoordinates[$key] = [$relation->getDimensionalName(), $relation->variesByAttribute(), $relation->getReadCoordinate()->key()];
    }

    /**
     * A dimensional relation loaded at another coordinate is loaded again.
     */
    public function getRelationValue($key)
    {
        if (isset($this->dimensionalRelationCoordinates[$key]) && ! $this->dimensionalRelationIsCurrent($key)) {
            unset($this->relations[$key], $this->dimensionalRelationCoordinates[$key]);
        }

        return parent::getRelationValue($key);
    }

    /**
     * A relation set from outside is kept as it is, at every coordinate.
     */
    public function setRelation($relation, $value)
    {
        unset($this->dimensionalRelationCoordinates[$relation]);

        return parent::setRelation($relation, $value);
    }

    public function unsetRelation($relation)
    {
        unset($this->dimensionalRelationCoordinates[$relation]);

        return parent::unsetRelation($relation);
    }

    public function setRelations(array $relations)
    {
        $this->dimensionalRelationCoordinates = [];

        return parent::setRelations($relations);
    }

    public function unsetRelations()
    {
        $this->dimensionalRelationCoordinates = [];

        return parent::unsetRelations();
    }

    /**
     * Dimensional relations serialize as read at the current coordinate.
     *
     * @return array<string, mixed>
     */
    public function relationsToArray()
    {
        foreach (array_keys($this->dimensionalRelationCoordinates) as $key) {
            if (! $this->dimensionalRelationIsCurrent($key)) {
                $this->getRelationValue($key);
            }
        }

        return parent::relationsToArray();
    }

    /**
     * Lazily loaded dimensional relations remember their coordinate too.
     */
    protected function getRelationshipFromMethod($method)
    {
        $relation = Relation::withConstraintsForNestedRelation(fn () => $this->$method());

        if (! $relation instanceof DimensionalRelation) {
            $this->ensureNotDimensionalRelation($method, 'its dimensional*() method');

            return parent::getRelationshipFromMethod($method);
        }

        $results = $relation->getResults();
        $this->setRelation($method, $results);
        $this->rememberDimensionalRelation($method, $relation);

        return $results;
    }

    /**
     * Builds the dimensional relation the dimensional*() method asked for;
     * a declared dimensional relation built with the plain method fails.
     */
    protected function newBelongsToMany(Builder $query, Model $parent, $table, $foreignPivotKey, $relatedPivotKey, $parentKey, $relatedKey, $relationName = null)
    {
        if ($this->buildingDimensionalRelation !== null && $this->buildingDimensionalRelation === $relationName) {
            return new DimensionalBelongsToMany($query, $parent, $table, $foreignPivotKey, $relatedPivotKey, $parentKey, $relatedKey, $relationName);
        }

        $this->ensureNotDimensionalRelation($relationName, 'dimensionalBelongsToMany');

        return parent::newBelongsToMany($query, $parent, $table, $foreignPivotKey, $relatedPivotKey, $parentKey, $relatedKey, $relationName);
    }

    protected function newMorphToMany(Builder $query, Model $parent, $name, $table, $foreignPivotKey, $relatedPivotKey, $parentKey, $relatedKey, $relationName = null, $inverse = false)
    {
        if ($this->buildingDimensionalRelation !== null && $this->buildingDimensionalRelation === $relationName) {
            return new DimensionalMorphToMany($query, $parent, $name, $table, $foreignPivotKey, $relatedPivotKey, $parentKey, $relatedKey, $relationName, $inverse);
        }

        $this->ensureNotDimensionalRelation($relationName, $inverse ? 'dimensionalMorphedByMany' : 'dimensionalMorphToMany');

        return parent::newMorphToMany($query, $parent, $name, $table, $foreignPivotKey, $relatedPivotKey, $parentKey, $relatedKey, $relationName, $inverse);
    }

    protected function newBelongsTo(Builder $query, Model $child, $foreignKey, $ownerKey, $relation)
    {
        if ($this->buildingDimensionalRelation !== null && $this->buildingDimensionalRelation === $relation) {
            return new DimensionalBelongsTo($query, $child, $foreignKey, $ownerKey, $relation);
        }

        if (is_string($foreignKey) && $this->isDimensionalAttribute($foreignKey)) {
            throw InvalidDimensionalModelException::relationMismatch(static::class, (string) $relation, "its foreign key [{$foreignKey}] is dimensional: build it with dimensionalBelongsTo()");
        }

        return parent::newBelongsTo($query, $child, $foreignKey, $ownerKey, $relation);
    }

    protected function newHasOne(Builder $query, Model $parent, $foreignKey, $localKey)
    {
        return $this->buildingDimensionalRelation !== null
            ? new DimensionalHasOne($query, $parent, $foreignKey, $localKey, $this->buildingDimensionalRelation)
            : parent::newHasOne($query, $parent, $foreignKey, $localKey);
    }

    protected function newHasMany(Builder $query, Model $parent, $foreignKey, $localKey)
    {
        return $this->buildingDimensionalRelation !== null
            ? new DimensionalHasMany($query, $parent, $foreignKey, $localKey, $this->buildingDimensionalRelation)
            : parent::newHasMany($query, $parent, $foreignKey, $localKey);
    }

    protected function newMorphOne(Builder $query, Model $parent, $type, $id, $localKey)
    {
        return $this->buildingDimensionalRelation !== null
            ? new DimensionalMorphOne($query, $parent, $type, $id, $localKey, $this->buildingDimensionalRelation)
            : parent::newMorphOne($query, $parent, $type, $id, $localKey);
    }

    protected function newMorphMany(Builder $query, Model $parent, $type, $id, $localKey)
    {
        return $this->buildingDimensionalRelation !== null
            ? new DimensionalMorphMany($query, $parent, $type, $id, $localKey, $this->buildingDimensionalRelation)
            : parent::newMorphMany($query, $parent, $type, $id, $localKey);
    }

    protected function newMorphTo(Builder $query, Model $parent, $foreignKey, $ownerKey, $type, $relation)
    {
        if ($this->buildingDimensionalRelation !== null && $this->buildingDimensionalRelation === $relation) {
            return new DimensionalMorphTo($query, $parent, $foreignKey, $ownerKey, $type, $relation);
        }

        if (is_string($type) && $this->isDimensionalAttribute($type)) {
            throw InvalidDimensionalModelException::relationMismatch(static::class, (string) $relation, "its morph type [{$type}] is dimensional: build it with dimensionalMorphTo()");
        }

        return parent::newMorphTo($query, $parent, $foreignKey, $ownerKey, $type, $relation);
    }

    protected function newHasManyThrough(Builder $query, Model $farParent, Model $throughParent, $firstKey, $secondKey, $localKey, $secondLocalKey)
    {
        return $this->buildingDimensionalRelation !== null
            ? new DimensionalHasManyThrough($query, $farParent, $throughParent, $firstKey, $secondKey, $localKey, $secondLocalKey, $this->buildingDimensionalRelation, $this->buildingCoordinateOn)
            : parent::newHasManyThrough($query, $farParent, $throughParent, $firstKey, $secondKey, $localKey, $secondLocalKey);
    }

    protected function newHasOneThrough(Builder $query, Model $farParent, Model $throughParent, $firstKey, $secondKey, $localKey, $secondLocalKey)
    {
        return $this->buildingDimensionalRelation !== null
            ? new DimensionalHasOneThrough($query, $farParent, $throughParent, $firstKey, $secondKey, $localKey, $secondLocalKey, $this->buildingDimensionalRelation, $this->buildingCoordinateOn)
            : parent::newHasOneThrough($query, $farParent, $throughParent, $firstKey, $secondKey, $localKey, $secondLocalKey);
    }

    /**
     * @template TRelation of Relation
     *
     * @param  \Closure(): TRelation  $build
     * @return TRelation
     */
    private function buildDimensionalRelation(string $relation, \Closure $build): Relation
    {
        // Fails unless the relation is declared.
        $this->getModelDimensions()->relationDimensionsOf($relation);

        $this->buildingDimensionalRelation = $relation;

        try {
            return $build();
        } finally {
            $this->buildingDimensionalRelation = null;
            $this->buildingCoordinateOn = 'far';
        }
    }

    private function ensureNotDimensionalRelation(?string $relation, string $method): void
    {
        if ($relation !== null && $this->getModelDimensions()->isDimensionalRelation($relation)) {
            throw InvalidDimensionalModelException::relationMismatch(static::class, $relation, "it is declared dimensional: build it with {$method}()");
        }
    }

    private function dimensionalRelationIsCurrent(string $key): bool
    {
        [$name, $isAttribute, $coordinate] = $this->dimensionalRelationCoordinates[$key];
        $dimensions = $this->getModelDimensions();

        return ($isAttribute ? $dimensions->coordinate($name) : $dimensions->relationCoordinate($name))->key() === $coordinate;
    }
}
