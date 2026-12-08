<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Exceptions;

use RuntimeException;

final class MissingDimensionalValueException extends RuntimeException implements ContentDimensionsException
{
    public function __construct(
        public readonly string $model,
        public readonly mixed $key,
        public readonly string $attribute,
        public readonly string $coordinate,
        public readonly bool $fallback,
    ) {
        parent::__construct(sprintf(
            'Model [%s]%s has no value for [%s] at [%s]%s.',
            $model,
            is_int($key) || is_string($key) ? " with key [{$key}]" : '',
            $attribute,
            $coordinate,
            $fallback ? ' or any of its fallbacks' : '',
        ));
    }
}
