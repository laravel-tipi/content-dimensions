<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Attributes;

use Attribute;

/**
 * Dimensional attributes a model must have at a context to exist there:
 *
 *     #[Required(['name'])]
 *
 * A wine without a name in Georgian has no Georgian variant, so queries in
 * Georgian don't find it, and route model binding returns 404.
 *
 * Read from the class and its parents (HasVariants models only).
 */
#[Attribute(Attribute::TARGET_CLASS | Attribute::IS_REPEATABLE)]
readonly class Required
{
    /**
     * @param  list<string>  $attributes
     */
    public function __construct(
        public array $attributes,
    ) {}
}
