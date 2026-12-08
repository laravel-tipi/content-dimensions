<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Attributes;

use Attribute;
use Tipi\ContentDimensions\Contracts\CandidateResolver;

/**
 * Overrides the configured candidate resolver (tipi.content-dimensions.resolver)
 * for a class, or for some of its attributes:
 *
 *     #[FallbackResolver(MarketFirstResolver::class, attributes: ['bottle'])]
 *
 * The resolver receives the chains in the attribute's fallback order, so
 * it composes with #[FallbackOrder]. Attribute-level resolvers win over
 * the class-level resolver.
 */
#[Attribute(Attribute::TARGET_CLASS | Attribute::IS_REPEATABLE)]
final readonly class FallbackResolver
{
    /**
     * @param  class-string<CandidateResolver>  $resolver
     * @param  list<string>|null  $attributes  Null for the whole class.
     */
    public function __construct(
        public string $resolver,
        public ?array $attributes = null,
    ) {}
}
