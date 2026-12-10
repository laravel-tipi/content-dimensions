<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Schemas;

use Tipi\DbSchema\Attributes\Column;
use Tipi\DbSchema\Attributes\Id;
use Tipi\DbSchema\Attributes\Timestamps;
use Tipi\DbSchema\Attributes\Unique;
use Tipi\DbSchema\Schema;

/**
 * The shared table's columns (HasSharedTableDimensions): one row per model,
 * attribute and coordinate, the value as JSON.
 *
 * The owner_id column comes from one of the MorphKeys traits, for the
 * configured key type. Applications that declare the table themselves
 * (shared.register_schema false) extend this class and use the trait of
 * their key type.
 *
 * The unique key finds a model's rows and makes each value unique, so
 * concurrent writers update one row instead of adding two. Attribute
 * arguments cannot follow a configured table name, so it is named after
 * the package; the name is correct for any table name.
 */
#[Timestamps]
#[Unique(columns: ['owner_type', 'owner_id', 'attribute', 'coordinate'], name: 'tipi_dimensional_values_owner_unique')]
abstract class DimensionalValueColumns extends Schema
{
    public const int ATTRIBUTE_LENGTH = 64;

    public const int COORDINATE_LENGTH = 255;

    #[Id]
    public int $id;

    #[Column(length: 255)]
    public string $owner_type;

    #[Column(length: self::ATTRIBUTE_LENGTH)]
    public string $attribute;

    #[Column(length: self::COORDINATE_LENGTH)]
    public string $coordinate;

    #[Column(type: 'json', nullable: false)]
    public mixed $value;
}
