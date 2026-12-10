<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Schemas;

use Tipi\ContentDimensions\Schemas\MorphKeys\StringMorphKey;
use Tipi\DbSchema\TableMetadata;

/**
 * The package's shared table for "string" keys: the configured model's table
 * and connection. Registered when shared.register_schema is true and
 * polymorphic.key_type resolves to "string".
 */
final class StringKeyDimensionalValueSchema extends DimensionalValueColumns
{
    use StringMorphKey;

    public static function tableMetadata(): TableMetadata
    {
        return ConfiguredTable::shared();
    }
}
