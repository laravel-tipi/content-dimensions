<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Config;

use Tipi\ContentDimensions\Concerns\ValidatesConfiguration;
use Tipi\ContentDimensions\Exceptions\InvalidContentDimensionsConfigurationException;
use Tipi\ContentDimensions\Models\DimensionalValue;

/**
 * Shared table storage (tipi.content-dimensions.shared). The model carries
 * the table name and connection, so there is one place to configure them.
 */
final readonly class SharedTableConfig
{
    use ValidatesConfiguration;

    private const array KEYS = ['register_schema', 'model'];

    /**
     * @param  bool  $registerSchema  Register the table's schema with laravel-tipi/db-schema.
     * @param  class-string<DimensionalValue>  $model
     */
    private function __construct(
        public bool $registerSchema,
        public string $model,
    ) {}

    /**
     * @param  array<array-key, mixed>  $config
     *
     * @throws InvalidContentDimensionsConfigurationException
     */
    public static function fromArray(array $config): self
    {
        self::assertKnownKeys($config, 'shared', self::KEYS);

        return new self(
            registerSchema: self::boolValue($config['register_schema'] ?? null, 'shared.register_schema'),
            model: self::subclassOf($config['model'] ?? null, 'shared.model', DimensionalValue::class),
        );
    }
}
