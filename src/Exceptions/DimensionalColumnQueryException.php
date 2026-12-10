<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Exceptions;

use LogicException;

/**
 * A query used a dimensional attribute as a column of the model's table.
 */
final class DimensionalColumnQueryException extends LogicException implements ContentDimensionsException
{
    public function __construct(
        public readonly string $model,
        public readonly string $attribute,
    ) {
        parent::__construct(sprintf(
            'Attribute [%s] of [%s] varies by dimension and is not a column: query it with whereDimensional() or orderByDimensional(). '
            .'With firstOrCreate() and similar methods, look the model up by a column and pass [%s] in the values.',
            $attribute,
            $model,
            $attribute,
        ));
    }
}
