<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Schemas;

use Tipi\ContentDimensions\Schemas\MorphKeys\UlidMorphKey;
use Tipi\DbSchema\TableMetadata;

/**
 * The package's shared table for "ulid" keys: the configured model's table
 * and connection. Registered when shared.register_schema is true and
 * polymorphic.key_type resolves to "ulid".
 */
final class UlidKeyDimensionalValueSchema extends DimensionalValueColumns
{
    use UlidMorphKey;

    public static function tableMetadata(): TableMetadata
    {
        return ConfiguredTable::shared();
    }
}
