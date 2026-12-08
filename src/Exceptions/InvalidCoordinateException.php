<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Exceptions;

use InvalidArgumentException;
use Tipi\ContentDimensions\Coordinate;

/**
 * A coordinate, or a value for one of its dimensions, is invalid.
 */
final class InvalidCoordinateException extends InvalidArgumentException implements ContentDimensionsException
{
    public static function invalidDimension(mixed $dimension): self
    {
        return new self(sprintf(
            'Invalid dimension key [%s]: keys must match %s.',
            is_scalar($dimension) ? (string) $dimension : get_debug_type($dimension),
            Coordinate::KEY_PATTERN,
        ));
    }

    public static function invalidValue(string $dimension, mixed $value): self
    {
        return new self(sprintf(
            'Invalid value [%s] for dimension [%s]: values must be strings matching %s.',
            is_scalar($value) ? (string) $value : get_debug_type($value),
            $dimension,
            Coordinate::VALUE_PATTERN,
        ));
    }

    public static function unknownValue(string $dimension, string $value): self
    {
        return new self("Dimension [{$dimension}] has no value [{$value}].");
    }

    public static function missingDimension(string $coordinate, string $dimension): self
    {
        return new self("Coordinate [{$coordinate}] has no value for dimension [{$dimension}].");
    }

    /**
     * @param  list<string>  $dimensions
     */
    public static function mismatch(string $class, string $attribute, string $coordinate, array $dimensions): self
    {
        return new self(sprintf(
            'Attribute [%s] of [%s] varies by [%s], so it cannot be stored at [%s].',
            $attribute,
            $class,
            implode(', ', $dimensions),
            $coordinate,
        ));
    }

    public static function malformedKey(string $key, string $reason): self
    {
        return new self("Malformed coordinate key [{$key}]: {$reason}.");
    }
}
