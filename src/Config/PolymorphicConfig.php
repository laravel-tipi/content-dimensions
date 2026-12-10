<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Config;

use Illuminate\Database\Schema\Builder;
use Tipi\ContentDimensions\Concerns\ValidatesConfiguration;
use Tipi\ContentDimensions\Exceptions\InvalidContentDimensionsConfigurationException;
use Tipi\ContentDimensions\Support\MorphKeyType;

/**
 * The owner keys of the shared table (tipi.content-dimensions.polymorphic).
 */
final readonly class PolymorphicConfig
{
    use ValidatesConfiguration;

    private const array KEYS = ['key_type'];

    /**
     * @param  MorphKeyType|null  $keyType  Null follows Laravel's default morph key type.
     */
    private function __construct(
        public ?MorphKeyType $keyType,
    ) {}

    /**
     * @param  array<array-key, mixed>  $config
     *
     * @throws InvalidContentDimensionsConfigurationException
     */
    public static function fromArray(array $config): self
    {
        self::assertKnownKeys($config, 'polymorphic', self::KEYS);

        $value = $config['key_type'] ?? null;
        $keyType = is_string($value) ? MorphKeyType::tryFrom($value) : null;

        if ($value !== null && $keyType === null) {
            throw InvalidContentDimensionsConfigurationException::invalid('polymorphic.key_type', 'null or one of "int", "uuid", "ulid", "string"', $value);
        }

        return new self(keyType: $keyType);
    }

    /**
     * The configured key type, or Laravel's default morph key type
     * (Schema::morphUsingUuids(), morphUsingUlids()) as it is now.
     */
    public function resolvedKeyType(): MorphKeyType
    {
        return $this->keyType ?? MorphKeyType::from(Builder::$defaultMorphKeyType);
    }
}
