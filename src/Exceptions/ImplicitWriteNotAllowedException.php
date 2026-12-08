<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Exceptions;

use LogicException;

/**
 * A write left the value of a dimension to the context, but that
 * dimension requires writes to name it.
 */
final class ImplicitWriteNotAllowedException extends LogicException implements ContentDimensionsException
{
    public function __construct(
        public readonly string $class,
        public readonly string $attribute,
        public readonly string $dimension,
    ) {
        parent::__construct(sprintf(
            'Attribute [%s] of [%s] varies by [%s], which does not allow implicit writes. Name its value: $model->at(%s: ...)->%s = ..., or setDimensionalValue().',
            $attribute,
            $class,
            $dimension,
            $dimension,
            $attribute,
        ));
    }
}
