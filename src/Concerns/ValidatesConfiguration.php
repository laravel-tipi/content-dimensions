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
     * @return array<array-key, mixed>
     *
     * @throws InvalidContentDimensionsConfigurationException
     */
    private static function arrayValue(mixed $value, string $key): array
    {
        return is_array($value) ? $value : throw InvalidContentDimensionsConfigurationException::invalid($key, 'an array', $value);
    }

    /**
     * @throws InvalidContentDimensionsConfigurationException
     */
    private static function boolValue(mixed $value, string $key): bool
    {
        return is_bool($value) ? $value : throw InvalidContentDimensionsConfigurationException::invalid($key, 'a boolean', $value);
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
            : throw InvalidContentDimensionsConfigurationException::invalid($key, (interface_exists($base) ? 'a class implementing' : 'a class extending')." [{$base}]", $value);
    }
}
