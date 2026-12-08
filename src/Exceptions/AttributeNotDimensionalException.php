<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Exceptions;

use InvalidArgumentException;

final class AttributeNotDimensionalException extends InvalidArgumentException implements ContentDimensionsException
{
    public function __construct(
        public readonly string $class,
        public readonly string $attribute,
    ) {
        parent::__construct("Attribute [{$attribute}] of [{$class}] does not vary by any dimension.");
    }
}
