<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Relations;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Tipi\ContentDimensions\Relations\Concerns\RanksPivotCoordinates;

/**
 * A many-to-many relation that varies by dimensions: its pivot table has a
 * "coordinate" column (part of its unique key). Built by
 * HasDimensions::dimensionalBelongsToMany().
 *
 * @template TRelatedModel of Model
 * @template TDeclaringModel of Model
 *
 * @extends BelongsToMany<TRelatedModel, TDeclaringModel>
 */
class DimensionalBelongsToMany extends BelongsToMany implements DimensionalRelation
{
    use RanksPivotCoordinates;

    public function __construct(
        Builder $query,
        Model $parent,
        $table,
        $foreignPivotKey,
        $relatedPivotKey,
        $parentKey,
        $relatedKey,
        $relationName = null,
    ) {
        parent::__construct($query, $parent, $table, $foreignPivotKey, $relatedPivotKey, $parentKey, $relatedKey, $relationName);

        $this->initializeDimensionalPivot();
    }
}
