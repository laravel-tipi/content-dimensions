<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Attributes;

use Attribute;

/**
 * Overrides the configured fallback order (tipi.content-dimensions.fallback_order)
 * for a class, or for some of its attributes:
 *
 *     #[FallbackOrder(['locale', 'market'])]
 *     #[FallbackOrder(['market', 'locale'], attributes: ['back_label'])]
 *
 * The first dimension gives way first. The order must list every dimension
 * of the attributes it applies to; dimensions an attribute does not vary by
 * are skipped. Attribute-level orders win over the class-level order.
 */
#[Attribute(Attribute::TARGET_CLASS | Attribute::IS_REPEATABLE)]
final readonly class FallbackOrder
{
    /**
     * @param  list<string>  $order  Dimension keys.
     * @param  list<string>|null  $attributes  Null for the whole class.
     */
    public function __construct(
        public array $order,
        public ?array $attributes = null,
    ) {}
}
