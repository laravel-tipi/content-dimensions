<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Relations;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphOne;
use Tipi\ContentDimensions\Relations\Concerns\RanksRelatedCoordinates;

/**
 * A MorphOne relation that varies by dimensions: the related table has a
 * "coordinate" column. Built by HasDimensions::dimensionalMorphOne().
 *
 * @template TRelatedModel of Model
 * @template TDeclaringModel of Model
 *
 * @extends MorphOne<TRelatedModel, TDeclaringModel>
 */
class DimensionalMorphOne extends MorphOne implements DimensionalRelation
{
    use RanksRelatedCoordinates;

    public function __construct(Builder $query, Model $parent, $type, $id, $localKey, string $relation)
    {
        parent::__construct($query, $parent, $type, $id, $localKey);

        $this->initializeDimensionalRelation($relation);
    }
}
