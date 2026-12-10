<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Attributes;

use Attribute;

/**
 * Dimensional attributes whose resolved values are copied into the
 * variants table, so queries can filter and sort by them without an
 * index. Indexed attributes are always copied.
 *
 *     #[Copied(['bottle_name', 'gross_weight' => 'decimal:2'])]
 *
 * Every attribute's variant also stores the coordinate its value comes
 * from, so reads fetch the value by exact key. A copied column's type
 * comes from the cast given here, else from table storage's row model,
 * else it is a string of 255 characters; "string:500" sets another
 * length.
 *
 * Read from the class and its parents (HasVariants models only).
 */
#[Attribute(Attribute::TARGET_CLASS | Attribute::IS_REPEATABLE)]
readonly class Copied
{
    /**
     * @param  array<int|string, string>  $attributes  Names, or names => casts.
     */
    public function __construct(
        public array $attributes,
    ) {}
}
