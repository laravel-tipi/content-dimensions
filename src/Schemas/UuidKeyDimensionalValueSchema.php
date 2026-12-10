<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Schemas;

use Tipi\ContentDimensions\Schemas\MorphKeys\UuidMorphKey;
use Tipi\DbSchema\TableMetadata;

/**
 * The package's shared table for "uuid" keys: the configured model's table
 * and connection. Registered when shared.register_schema is true and
 * polymorphic.key_type resolves to "uuid".
 */
final class UuidKeyDimensionalValueSchema extends DimensionalValueColumns
{
    use UuidMorphKey;

    public static function tableMetadata(): TableMetadata
    {
        return ConfiguredTable::shared();
    }
}
