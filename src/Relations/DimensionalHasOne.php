<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Relations;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Tipi\ContentDimensions\Relations\Concerns\RanksRelatedCoordinates;

/**
 * A HasOne relation that varies by dimensions: the related table has a
 * "coordinate" column. Built by HasDimensions::dimensionalHasOne().
 *
 * @template TRelatedModel of Model
 * @template TDeclaringModel of Model
 *
 * @extends HasOne<TRelatedModel, TDeclaringModel>
 */
class DimensionalHasOne extends HasOne implements DimensionalRelation
{
    use RanksRelatedCoordinates;

    public function __construct(Builder $query, Model $parent, $foreignKey, $localKey, string $relation)
    {
        parent::__construct($query, $parent, $foreignKey, $localKey);

        $this->initializeDimensionalRelation($relation);
    }
}
