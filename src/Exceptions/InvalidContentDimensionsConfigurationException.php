<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Exceptions;

use InvalidArgumentException;

/**
 * The package configuration (tipi.content-dimensions) is malformed. Thrown
 * when the configuration is first used, never while the application boots.
 */
final class InvalidContentDimensionsConfigurationException extends InvalidArgumentException implements ContentDimensionsException
{
    public const string ROOT = 'tipi.content-dimensions';

    /**
     * @param  string  $key  The offending key below the root, or '' for the root itself.
     */
    public static function invalid(string $key, string $expectation, mixed $value): self
    {
        return new self('Invalid configuration ['.self::key($key)."]: expected {$expectation}, ".get_debug_type($value).' given.');
    }

    /**
     * @param  list<string>  $allowed
     */
    public static function unknownKey(string $key, array $allowed): self
    {
        return new self('Unknown configuration key ['.self::key($key).'], expected one of: '.implode(', ', $allowed).'.');
    }

    /**
     * @param  list<string>  $order
     * @param  list<string>  $registered
     */
    public static function fallbackOrderMismatch(array $order, array $registered): self
    {
        return new self(sprintf(
            'Invalid configuration [%s]: [%s] must list every registered dimension exactly once: [%s].',
            self::key('fallback_order'),
            implode(', ', $order),
            implode(', ', $registered),
        ));
    }

    private static function key(string $key): string
    {
        return $key === '' ? self::ROOT : self::ROOT.'.'.$key;
    }
}
