<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Exceptions;

use UnexpectedValueException;

/**
 * Stored dimensional values could not be read: a JSON column that is not
 * an object keyed by coordinate, or a shared row that is not valid JSON.
 */
final class MalformedDimensionalValuesException extends UnexpectedValueException implements ContentDimensionsException
{
    public function __construct(
        public readonly string $model,
        public readonly string $attribute,
    ) {
        parent::__construct("The stored values of [{$attribute}] of [{$model}] are malformed: expected JSON keyed by coordinate.");
    }
}
