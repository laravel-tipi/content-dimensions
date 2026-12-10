<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Relations;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Tipi\ContentDimensions\Relations\Concerns\RanksRelatedCoordinates;

/**
 * A HasMany relation that varies by dimensions: the related table has a
 * "coordinate" column. Built by HasDimensions::dimensionalHasMany().
 *
 * @template TRelatedModel of Model
 * @template TDeclaringModel of Model
 *
 * @extends HasMany<TRelatedModel, TDeclaringModel>
 */
class DimensionalHasMany extends HasMany implements DimensionalRelation
{
    use RanksRelatedCoordinates;

    public function __construct(Builder $query, Model $parent, $foreignKey, $localKey, string $relation)
    {
        parent::__construct($query, $parent, $foreignKey, $localKey);

        $this->initializeDimensionalRelation($relation);
    }
}
