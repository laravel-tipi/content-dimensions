<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Relations;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphToMany;
use Tipi\ContentDimensions\Relations\Concerns\RanksPivotCoordinates;

/**
 * A polymorphic many-to-many relation (morphToMany, morphedByMany) that
 * varies by dimensions: its pivot table has a "coordinate" column. Built
 * by HasDimensions::dimensionalMorphToMany() and dimensionalMorphedByMany().
 *
 * @template TRelatedModel of Model
 * @template TDeclaringModel of Model
 *
 * @extends MorphToMany<TRelatedModel, TDeclaringModel>
 */
class DimensionalMorphToMany extends MorphToMany implements DimensionalRelation
{
    use RanksPivotCoordinates;

    public function __construct(
        Builder $query,
        Model $parent,
        $name,
        $table,
        $foreignPivotKey,
        $relatedPivotKey,
        $parentKey,
        $relatedKey,
        $relationName = null,
        $inverse = false,
    ) {
        parent::__construct($query, $parent, $name, $table, $foreignPivotKey, $relatedPivotKey, $parentKey, $relatedKey, $relationName, $inverse);

        $this->initializeDimensionalPivot();
    }
}
