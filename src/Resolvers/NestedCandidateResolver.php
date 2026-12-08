<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Resolvers;

use Tipi\ContentDimensions\Contracts\CandidateResolver;
use Tipi\ContentDimensions\Coordinate;

/**
 * The default resolver: every combination of the chains, the first
 * dimension in fallback order varying fastest.
 *
 * With the order [market, locale], market germany → eu and locale de → en:
 *
 *     germany/de, eu/de, germany/en, eu/en
 *
 * The market gives way first: every market is tried in German before any
 * English value is used.
 */
final readonly class NestedCandidateResolver implements CandidateResolver
{
    public function candidates(array $chains): array
    {
        $combinations = [[]];

        // The last dimension in fallback order is the outermost loop.
        foreach (array_reverse($chains, preserve_keys: true) as $dimension => $chain) {
            $next = [];

            foreach ($combinations as $combination) {
                foreach ($chain as $value) {
                    $next[] = [...$combination, $dimension => $value];
                }
            }

            $combinations = $next;
        }

        return array_map(Coordinate::of(...), $combinations);
    }
}
