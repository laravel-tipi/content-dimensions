<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Support;

use Tipi\ContentDimensions\Contracts\CandidateResolver;

/**
 * A class's declarations as written, merged across its parents and both
 * declaration forms, checked for structure but not yet against the
 * registered dimensions or the configuration.
 *
 * @internal
 */
final readonly class Declaration
{
    /**
     * @param  array<string, non-empty-list<string>>  $attributes  Attribute => dimension keys, unordered.
     * @param  non-empty-list<string>|null  $order  The class-level fallback order.
     * @param  array<string, non-empty-list<string>>  $attributeOrders  Attribute (or relation) => fallback order.
     * @param  class-string<CandidateResolver>|null  $resolver  The class-level resolver.
     * @param  array<string, class-string<CandidateResolver>>  $attributeResolvers  Attribute (or relation) => resolver.
     * @param  array<string, non-empty-list<string>>  $relations  Relation => dimension keys, unordered.
     */
    public function __construct(
        public array $attributes,
        public ?array $order,
        public array $attributeOrders,
        public ?string $resolver,
        public array $attributeResolvers,
        public array $relations = [],
    ) {}
}
