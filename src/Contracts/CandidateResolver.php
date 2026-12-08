<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Contracts;

use Tipi\ContentDimensions\Coordinate;

/**
 * Turns fallback chains into the ordered coordinates a read tries; the
 * first one with a stored non-null value wins.
 *
 * Implementations must be pure: the same chains always give the same
 * candidates. Reads, SQL (COALESCE over candidates) and eager loading all
 * rely on it.
 */
interface CandidateResolver
{
    /**
     * @param  array<string, non-empty-list<string>>  $chains  Dimension key => [value, ...fallbacks],
     *                                                         in fallback order: the first dimension gives way first.
     *                                                         Empty for an attribute without dimensions.
     * @return list<Coordinate>
     */
    public function candidates(array $chains): array;
}
