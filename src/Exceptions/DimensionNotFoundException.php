<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Exceptions;

use RuntimeException;

final class DimensionNotFoundException extends RuntimeException implements ContentDimensionsException
{
    public function __construct(
        public readonly string $dimension,
    ) {
        parent::__construct("Dimension [{$dimension}] is not registered.");
    }
}
