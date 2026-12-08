<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Attributes;

use Attribute;

/**
 * Declares which attributes of a class vary by a dimension:
 *
 *     #[Dimensional('market', ['bottle_name', 'volume'])]
 *     #[Dimensional('locale', ['name', 'bottle_name'])]
 *     class Wine extends Model {}
 *
 * An attribute listed for several dimensions varies by all of them, in the
 * configured fallback order (declaration order is ignored). Packages extend
 * it with a fixed dimension, e.g. #[Translatable(['name'])].
 *
 * Declarations are read from the class and its parents. A class that
 * declares a dimension replaces its parents' list for that dimension.
 */
#[Attribute(Attribute::TARGET_CLASS | Attribute::IS_REPEATABLE)]
readonly class Dimensional
{
    /**
     * @param  list<string>  $attributes
     */
    public function __construct(
        public string $dimension,
        public array $attributes,
    ) {}
}
