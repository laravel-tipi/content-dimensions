<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Schemas;

use Tipi\ContentDimensions\Schemas\MorphKeys\IntegerMorphKey;
use Tipi\DbSchema\TableMetadata;

/**
 * The package's shared table for "int" keys: the configured model's table
 * and connection. Registered when shared.register_schema is true and
 * polymorphic.key_type resolves to "int".
 */
final class IntegerKeyDimensionalValueSchema extends DimensionalValueColumns
{
    use IntegerMorphKey;

    public static function tableMetadata(): TableMetadata
    {
        return ConfiguredTable::shared();
    }
}
