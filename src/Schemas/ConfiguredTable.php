<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Schemas;

use Tipi\ContentDimensions\Config\SharedTableConfig;
use Tipi\DbSchema\TableMetadata;

/**
 * The table and connection of the configured shared model, for the
 * package's schemas: the table the package reads and writes is the one it
 * declares.
 *
 * @internal
 */
final class ConfiguredTable
{
    public static function shared(): TableMetadata
    {
        $model = resolve(SharedTableConfig::class)->model;
        $instance = new $model;

        return new TableMetadata(
            table: $instance->getTable(),
            connection: $instance->getConnectionName(),
            model: $model,
        );
    }
}
