<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Concerns;

use Tipi\ContentDimensions\Exceptions\InvalidContentDimensionsConfigurationException;

/**
 * Validation shared by the configuration objects. Values are checked,
 * never cast: a value of the wrong type is reported with its key instead
 * of being coerced into something that was not configured.
 *
 * @internal
 */
trait ValidatesConfiguration
{
    /**
     * @param  array<array-key, mixed>  $config
     * @param  list<string>  $allowed
     *
     * @throws InvalidContentDimensionsConfigurationException
     */
    private static function assertKnownKeys(array $config, string $prefix, array $allowed): void
    {
        foreach (array_keys($config) as $key) {
            if (! in_array($key, $allowed, true)) {
                throw InvalidContentDimensionsConfigurationException::unknownKey(ltrim("{$prefix}.{$key}", '.'), $allowed);
            }
        }
    }

    /**
     * @template T of object
     *
     * @param  class-string<T>  $base
     * @return class-string<T>
     *
     * @throws InvalidContentDimensionsConfigurationException
     */
    private static function subclassOf(mixed $value, string $key, string $base): string
    {
        return is_string($value) && is_a($value, $base, true)
            ? $value
            : throw InvalidContentDimensionsConfigurationException::invalid($key, "a class implementing [{$base}]", $value);
    }
}
