<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Attributes;

use Attribute;

/**
 * Variant columns to index, within each served context, for filtering and sorting:
 *
 *     #[Indexed(['name', 'bottle_volume' => 'integer'])]
 *
 * An indexed attribute is also copied into its variants table; a cast
 * gives its column's type (see Copied).
 *
 * Read from the class and its parents (HasVariants models only).
 */
#[Attribute(Attribute::TARGET_CLASS | Attribute::IS_REPEATABLE)]
readonly class Indexed
{
    /**
     * @param  array<int|string, string>  $attributes  Names, or names => casts.
     */
    public function __construct(
        public array $attributes,
    ) {}
}
