<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Schemas;

use Tipi\ContentDimensions\Config\VariantsConfig;
use Tipi\DbSchema\Attributes\Column;
use Tipi\DbSchema\Attributes\Id;
use Tipi\DbSchema\Attributes\Unique;
use Tipi\DbSchema\Schema;
use Tipi\DbSchema\TableMetadata;

/**
 * The integer ids of dimension values, shared by every variants table:
 * ('locale', 'de') => 7. Registered when variants are configured.
 */
#[Unique(columns: ['dimension', 'value'], name: 'tipi_dimension_values_unique')]
final class DimensionValueSchema extends Schema
{
    #[Id]
    public int $id;

    #[Column(length: 64)]
    public string $dimension;

    #[Column(length: 191)]
    public string $value;

    public static function tableMetadata(): TableMetadata
    {
        return new TableMetadata(table: resolve(VariantsConfig::class)->dimensionValuesTable);
    }
}
