<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Support;

use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Grammars\PostgresGrammar;

/**
 * Narrows a correlated subquery over one model's rows to the rows at the
 * candidates, best-ranked first: with LIMIT 1, the value at the first
 * candidate that has one. A single candidate needs no ranking.
 *
 * A model has few rows, found by its key. On PostgreSQL the rank also
 * selects the candidates' rows: from PostgreSQL 17, "coordinate in (...)"
 * becomes part of the index search and the list is prepared again for
 * every model, several times slower. MySQL and SQLite are faster with "in".
 * See docs/query-performance.md.
 *
 * @internal
 */
final class RankedCandidates
{
    /**
     * @param  string  $coordinate  The qualified coordinate column.
     * @param  non-empty-list<string>  $candidates
     */
    public static function apply(Builder $query, string $coordinate, array $candidates): void
    {
        if (count($candidates) === 1) {
            $query->where($coordinate, $candidates[0]);

            return;
        }

        $rank = 'case '.$query->getGrammar()->wrap($coordinate).' '
            .implode(' ', array_map(static fn (int $rank): string => "when ? then {$rank}", array_keys($candidates)))
            .' end';

        if ($query->getGrammar() instanceof PostgresGrammar) {
            $query->whereRaw("{$rank} is not null", $candidates);
        } else {
            $query->whereIn($coordinate, $candidates);
        }

        $query->orderByRaw($rank, $candidates);
    }
}
