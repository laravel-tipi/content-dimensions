<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Tests\Fixtures\Resolvers;

use Tipi\ContentDimensions\Contracts\CandidateResolver;

/**
 * Broken on purpose: returns no candidates.
 */
final class EmptyResolver implements CandidateResolver
{
    public function candidates(array $chains): array
    {
        return [];
    }
}
