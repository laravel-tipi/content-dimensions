<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Tests\Fixtures\Resolvers;

use Tipi\ContentDimensions\Contracts\CandidateResolver;
use Tipi\ContentDimensions\Coordinate;

/**
 * Never falls back: only the requested coordinate.
 */
final readonly class ExactOnlyResolver implements CandidateResolver
{
    public function candidates(array $chains): array
    {
        return [Coordinate::of(array_map(static fn (array $chain): string => $chain[0], $chains))];
    }
}
