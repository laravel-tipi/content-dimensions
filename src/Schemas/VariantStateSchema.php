<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Schemas;

use Tipi\ContentDimensions\Config\VariantsConfig;
use Tipi\DbSchema\Attributes\Column;
use Tipi\DbSchema\Attributes\PrimaryKey;
use Tipi\DbSchema\Schema;
use Tipi\DbSchema\TableMetadata;

/**
 * The structure each HasVariants model's variants were last rebuilt for
 * (a fingerprint), so content-dimensions:status can tell stale variants.
 * Registered when variants are configured.
 */
#[PrimaryKey(columns: ['model'])]
final class VariantStateSchema extends Schema
{
    #[Column(length: 255)]
    public string $model;

    #[Column(type: 'char', length: 64)]
    public string $fingerprint;

    #[Column(type: 'dateTime')]
    public string $built_at;

    public static function tableMetadata(): TableMetadata
    {
        return new TableMetadata(table: resolve(VariantsConfig::class)->statesTable);
    }
}
