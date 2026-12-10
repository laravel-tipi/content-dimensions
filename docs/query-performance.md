# Query performance: how fallback queries find a value

`whereDimensional()`, `orderByDimensional()` and `pluckDimensional()` with
fallback need, per model, the value at the first candidate coordinate that
has one. Table storage does this with one correlated subquery that ranks the
model's rows at the candidates:

```sql
(select v.bottle_name from wine_dimensional_values v
  where v.wine_id = wines.id
    and v.coordinate in (?, ?, …)        -- PostgreSQL: case … end is not null
    and v.bottle_name is not null
  order by case v.coordinate when ? then 0 when ? then 1 … end
  limit 1)
```

An exact query (`fallback: false`) is the same subquery with one candidate and
no ranking.

## Why not COALESCE

Translations coalesces one subquery per fallback locale. Both forms return the
same rows, but the ranked form was faster for every fallback query on every
database, and the gap grows with the number of candidates (market depth ×
locales). It is also the only one of the two that compares numeric strings
correctly on SQLite: `COALESCE()` has no type affinity there, so
`whereDimensional('volume', '>=', '700')` compared integers with text.

## PostgreSQL 17+ and `in (…)`

From PostgreSQL 17, `coordinate in (…)` becomes part of the index search on
`(wine_id, coordinate)`, and the candidate list is prepared again for every
model the subquery runs for. With 16 candidates over 20,000 wines this was
about 8× slower than filtering the few rows found by `wine_id` (336 ms vs
47 ms on PostgreSQL 18). On PostgreSQL the rank expression therefore also
selects the rows (`case … end is not null`), which is not used in the index
search. MySQL and SQLite are faster with `in (…)`, so they keep it.

## Results

`tests/Benchmarks/QueryBenchmarkTest.php`, 20,000 wines with about 9 rows each
(values mostly high in the market tree), queried at the leaf market in German.
Median milliseconds of seven runs, measured on 2026-12-08 with the
`compose.yaml` servers on one machine; COALESCE is the form that was replaced.

Depth 4 (8 candidates for `bottle_name`):

| | SQLite | MySQL 8.4 | PostgreSQL 15 | PostgreSQL 18 |
|---|---|---|---|---|
| `where =` (fallback), COALESCE / ranked | 21.5 / 17.5 | 90.4 / 60.5 | 160.6 / 35.0 | 161.4 / 34.3 |
| `orderBy`, first 50 | 47.0 / 35.4 | 191.9 / 127.1 | 315.9 / 110.5 | 312.1 / 114.6 |
| `pluck` all | 37.7 / 33.7 | 127.3 / 93.3 | 204.7 / 58.1 | 205.3 / 55.0 |
| `where =` (exact) | 3.8 / 3.9 | 17.5 / 17.4 | 20.0 / 20.5 | 18.0 / 18.0 |

Depth 8 (16 candidates):

| | SQLite | MySQL 8.4 | PostgreSQL 15 | PostgreSQL 18 |
|---|---|---|---|---|
| `where =` (fallback), COALESCE / ranked | 42.9 / 24.1 | 168.8 / 73.0 | 303.7 / 39.7 | 303.1 / 40.4 |
| `orderBy`, first 50 | 122.1 / 49.4 | 351.6 / 151.4 | 597.2 / 134.6 | 587.7 / 137.5 |
| `pluck` all | 59.2 / 41.0 | 209.1 / 102.1 | 347.4 / 62.8 | 341.1 / 63.8 |
| `where =` (exact) | 3.9 / 3.9 | 17.7 / 17.6 | 18.4 / 18.1 | 18.7 / 17.9 |

Run it yourself:

```bash
docker compose up -d --wait
BENCH_WINES=20000 BENCH_DEPTH=8 CONTENT_DIMENSIONS_TEST_DB=pgsql CONTENT_DIMENSIONS_TEST_DB_PORT=54338 \
    CONTENT_DIMENSIONS_TEST_DB_PASSWORD=secret vendor/bin/pest tests/Benchmarks
```

Every query scans the models it filters: the subquery runs once per model.
For large tables, narrow the query by indexed columns of the model first.
