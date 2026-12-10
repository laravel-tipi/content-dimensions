<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Tipi\ContentDimensions\Tests\Fixtures\Dimensions\ChainMarketDimension;
use Tipi\ContentDimensions\Tests\Fixtures\Dimensions\LocaleDimension;
use Tipi\ContentDimensions\Tests\Fixtures\Models\Wine;
use Tipi\ContentDimensions\Tests\TestCase;

/*
 | Times the query scopes on one database. Not part of the test suite:
 |
 |   vendor/bin/pest tests/Benchmarks
 |   BENCH_WINES=20000 BENCH_DEPTH=6 CONTENT_DIMENSIONS_TEST_DB=pgsql ... vendor/bin/pest tests/Benchmarks
 |
 | BENCH_WINES wines in a market tree BENCH_DEPTH deep (m0 → … → default),
 | with values mostly high in the tree, as in an application. Queries run
 | at market m0, locale de: bottle_name has BENCH_DEPTH × 2 candidates.
 | Prints the median of seven runs per operation. docs/query-performance.md
 | has results, and why fallback queries rank rows instead of coalescing.
 */

define('BENCH_WINES', (int) (getenv('BENCH_WINES') ?: 2000));
define('BENCH_DEPTH', (int) (getenv('BENCH_DEPTH') ?: 4));

beforeEach(function (): void {
    ChainMarketDimension::$depth = BENCH_DEPTH;
    $this->app->singleton(ChainMarketDimension::class);
    $this->configureDimensions(['dimensions' => [ChainMarketDimension::class, LocaleDimension::class]]);
    app(LocaleDimension::class)->current = 'de';
});

function benchSeed(): void
{
    $now = now()->toDateTimeString();
    $middle = 'm'.intdiv(BENCH_DEPTH, 2);

    foreach (array_chunk(range(1, BENCH_WINES), 500) as $ids) {
        DB::table('wines')->insert(array_map(fn (int $id): array => ['id' => $id, 'abv' => 12, 'created_at' => $now, 'updated_at' => $now], $ids));
    }

    foreach (array_chunk(range(1, BENCH_WINES), 100) as $ids) {
        $rows = [];

        foreach ($ids as $id) {
            $row = fn (string $coordinate, array $values): array => [
                'wine_id' => $id, 'coordinate' => $coordinate, 'name' => null, 'bottle_name' => null, 'volume' => null, ...$values, 'created_at' => $now, 'updated_at' => $now,
            ];

            // Everyone: defaults; other locales add rows to scan past.
            $rows[] = $row('locale:en', ['name' => "Wine {$id}"]);
            $rows[] = $row('locale:en|market:default', ['bottle_name' => "Wine {$id}"]);
            $rows[] = $row('locale:ka|market:default', ['bottle_name' => "ღვინო {$id}"]);
            $rows[] = $row('locale:fr|market:default', ['bottle_name' => "Vin {$id}"]);
            $rows[] = $row('market:default', ['volume' => 750]);

            // Half: a German name and a regional override in the middle of the tree.
            if ($id % 2 === 0) {
                $rows[] = $row('locale:de', ['name' => "Wein {$id}"]);
                $rows[] = $row("locale:de|market:{$middle}", ['bottle_name' => "Wein {$id}"]);
                $rows[] = $row("market:{$middle}", ['volume' => 700]);
            }

            // A tenth: an override at the leaf.
            if ($id % 10 === 0) {
                $rows[] = $row('locale:de|market:m0', ['bottle_name' => "Wein {$id} lokal"]);
            }
        }

        DB::table('wine_dimensional_values')->insert($rows);
    }

    match (TestCase::databaseDriver()) {
        'pgsql' => DB::statement('analyze'),
        'mysql' => DB::statement('analyze table wines, wine_dimensional_values'),
        default => DB::statement('analyze'),
    };
}

/**
 * Median milliseconds of seven runs, after one warm-up run.
 */
function benchMedian(Closure $operation): float
{
    $operation();
    $times = [];

    for ($run = 0; $run < 7; $run++) {
        $start = hrtime(true);
        $operation();
        $times[] = (hrtime(true) - $start) / 1e6;
    }

    sort($times);

    return $times[3];
}

it('times the query scopes', function (): void {
    benchSeed();

    $operations = [
        'where = (fallback)' => fn () => Wine::whereDimensional('bottle_name', '=', 'Wein 1234')->count(),
        'where like (fallback)' => fn () => Wine::whereDimensional('bottle_name', 'like', '%77%')->count(),
        'where >= on market only' => fn () => Wine::whereDimensional('volume', '>=', 720)->count(),
        'order by, first 50' => fn () => Wine::orderByDimensional('bottle_name')->limit(50)->pluck('id')->all(),
        'pluck all' => fn () => Wine::pluckDimensional('bottle_name')->count(),
        'where = (exact)' => fn () => Wine::whereDimensional('bottle_name', '=', 'Wein 1234', fallback: false)->count(),
    ];

    $lines = [sprintf('%s, %d wines, depth %d (%d candidates for bottle_name), median ms:', TestCase::databaseDriver(), BENCH_WINES, BENCH_DEPTH, BENCH_DEPTH * 2)];

    foreach ($operations as $name => $operation) {
        $lines[] = sprintf('  %-26s %8.1f', $name, benchMedian($operation));
    }

    // The seeded values, read back through the scopes.
    expect(Wine::whereDimensional('bottle_name', '=', 'Wein 1234')->count())->toBe(1)
        ->and(Wine::whereDimensional('volume', '>=', 720)->count())->toBe(intdiv(BENCH_WINES + 1, 2));

    fwrite(STDOUT, "\n".implode("\n", $lines)."\n");
});
