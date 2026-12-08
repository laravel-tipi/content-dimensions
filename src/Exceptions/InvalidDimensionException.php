<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Exceptions;

use LogicException;
use Tipi\ContentDimensions\Coordinate;

/**
 * A dimension implementation breaks the Dimension contract: an invalid or
 * duplicate key, an invalid current value or a broken fallback chain.
 */
final class InvalidDimensionException extends LogicException implements ContentDimensionsException
{
    public static function invalidKey(string $class, string $key): self
    {
        return new self(sprintf(
            'Dimension [%s] has the invalid key [%s]: keys must match %s.',
            $class,
            $key,
            Coordinate::KEY_PATTERN,
        ));
    }

    public static function duplicateKey(string $key): self
    {
        return new self("A dimension with the key [{$key}] is already registered.");
    }

    public static function invalidCurrent(string $key, string $value): self
    {
        return new self(sprintf(
            'Dimension [%s] returned the invalid current value [%s]: values must match %s.',
            $key,
            $value,
            Coordinate::VALUE_PATTERN,
        ));
    }

    public static function invalidFallbacks(string $key, string $value, string $reason): self
    {
        return new self("Dimension [{$key}] returned invalid fallbacks for [{$value}]: {$reason}.");
    }
}
