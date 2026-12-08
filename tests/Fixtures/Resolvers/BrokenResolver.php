<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Tests\Fixtures\Resolvers;

use Tipi\ContentDimensions\Contracts\CandidateResolver;

final readonly class BrokenResolver implements CandidateResolver
{
    public function candidates(array $chains): array
    {
        return ['market:germany'];
    }
}
