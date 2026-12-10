<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Config;

use Tipi\ContentDimensions\Concerns\ValidatesConfiguration;
use Tipi\ContentDimensions\Contracts\CandidateResolver;
use Tipi\ContentDimensions\Contracts\Dimension;
use Tipi\ContentDimensions\Coordinate;
use Tipi\ContentDimensions\Exceptions\InvalidContentDimensionsConfigurationException;

/**
 * The package configuration (tipi.content-dimensions), validated as a
 * whole when it is first resolved. Each group is also bound in the
 * container, so services depend on the group they use. Whether the fallback order matches the registered
 * dimensions is checked by the registry, which also knows the dimensions
 * registered by other packages.
 */
final readonly class ContentDimensionsConfig
{
    use ValidatesConfiguration;

    private const array KEYS = ['dimensions', 'fallback_order', 'resolver', 'shared', 'polymorphic', 'variants'];

    /**
     * @param  list<class-string<Dimension>>  $dimensions
     * @param  list<string>|null  $fallbackOrder  Null for registration order.
     * @param  class-string<CandidateResolver>  $resolver
     */
    private function __construct(
        public array $dimensions,
        public ?array $fallbackOrder,
        public string $resolver,
        public SharedTableConfig $shared,
        public PolymorphicConfig $polymorphic,
        public VariantsConfig $variants,
    ) {}

    /**
     * @param  array<array-key, mixed>  $config
     *
     * @throws InvalidContentDimensionsConfigurationException
     */
    public static function fromArray(array $config): self
    {
        self::assertKnownKeys($config, '', self::KEYS);

        return new self(
            dimensions: self::dimensions($config['dimensions'] ?? null),
            fallbackOrder: self::fallbackOrder($config['fallback_order'] ?? null),
            resolver: self::subclassOf($config['resolver'] ?? null, 'resolver', CandidateResolver::class),
            shared: SharedTableConfig::fromArray(self::arrayValue($config['shared'] ?? null, 'shared')),
            polymorphic: PolymorphicConfig::fromArray(self::arrayValue($config['polymorphic'] ?? null, 'polymorphic')),
            variants: VariantsConfig::fromArray(self::arrayValue($config['variants'] ?? null, 'variants')),
        );
    }

    /**
     * @return list<class-string<Dimension>>
     */
    private static function dimensions(mixed $value): array
    {
        if (! is_array($value) || ! array_is_list($value)) {
            throw InvalidContentDimensionsConfigurationException::invalid('dimensions', 'a list of Dimension classes', $value);
        }

        $classes = [];

        foreach ($value as $index => $class) {
            $class = self::subclassOf($class, "dimensions.{$index}", Dimension::class);

            if (in_array($class, $classes, true)) {
                throw InvalidContentDimensionsConfigurationException::invalid("dimensions.{$index}", 'each class once', $class);
            }

            $classes[] = $class;
        }

        return $classes;
    }

    /**
     * @return list<string>|null
     */
    private static function fallbackOrder(mixed $value): ?array
    {
        if ($value === null) {
            return null;
        }

        if (! is_array($value) || ! array_is_list($value) || $value === []) {
            throw InvalidContentDimensionsConfigurationException::invalid('fallback_order', 'a non-empty list of dimension keys or null', $value);
        }

        foreach ($value as $index => $key) {
            if (! is_string($key) || ! Coordinate::isValidKey($key)) {
                throw InvalidContentDimensionsConfigurationException::invalid("fallback_order.{$index}", 'a dimension key', $key);
            }
        }

        if (count(array_unique($value)) !== count($value)) {
            throw InvalidContentDimensionsConfigurationException::invalid('fallback_order', 'each dimension key once', $value);
        }

        return $value;
    }
}
