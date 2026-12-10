<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Relations;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Tipi\ContentDimensions\Relations\Concerns\RanksThroughCoordinates;

/**
 * A HasManyThrough relation that varies by dimensions: the far or the
 * intermediate table has a "coordinate" column. Built by
 * HasDimensions::dimensionalHasManyThrough().
 *
 * @template TRelatedModel of Model
 * @template TIntermediateModel of Model
 * @template TDeclaringModel of Model
 *
 * @extends HasManyThrough<TRelatedModel, TIntermediateModel, TDeclaringModel>
 */
class DimensionalHasManyThrough extends HasManyThrough implements DimensionalRelation
{
    use RanksThroughCoordinates;

    public function __construct(Builder $query, Model $farParent, Model $throughParent, $firstKey, $secondKey, $localKey, $secondLocalKey, string $relation, string $coordinateOn = 'far')
    {
        parent::__construct($query, $farParent, $throughParent, $firstKey, $secondKey, $localKey, $secondLocalKey);

        $this->initializeDimensionalRelation($relation, $coordinateOn);
    }
}
