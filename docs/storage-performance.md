# Storage performance

This document shows what the package costs a real application at 1 million wines, for each storage
(table, JSON, shared table), compared with the same app on plain
Eloquent. Measured on PostgreSQL 18. The full numbers, including a breakdown
of every request, are in [benchmark-results.md](benchmark-results.md). How the
benchmark works is described in [benchmarks/README.md](../benchmarks/README.md).

## The app

- **A production-like Laravel 13 app.** It uses a database session, CSRF,
  authentication, permissions checked through roles, settings in the database
  cache, and route and config caches with debug mode off. Each request runs in
  a fresh process forked from a runner that holds a warm OPcache, as PHP-FPM
  serves a request.
- **1,000,000 wines,** with brands, grape varieties, places (region,
  appellation, country) and media. Each wine has about 40 plain attributes.
- **Dimensional attributes,** which are plain columns in the baseline:
  - by locale: `name`, `oak_details`, `winemakers_notes`, `eye`, `nose`,
    `palate`, `body`, `finish`, `ageing_potential`, `perceived_acidity`,
    `perceived_tannins`, `food_pairings`, `short_description` and
    `long_description`;
  - by market: `bottle_volume` and `gross_weight`;
  - by market and locale: `bottle_type`, `bottle_shape`, `bottle_name` and
    `bottle_closure`;
  - also the `name` of brands, grape varieties and places (by locale), and
    the wine's media (by market).
- **Realistic content.** Every wine has English and German texts and 0–6
  other locales, 4.9 on average, so about 15 KB of text per wine. The long
  description alone is 120–230 words per locale.
- **The baseline stores one locale.** It's the same app without the package:
  one value per attribute, with indexes on `name` and `bottle_volume`.

Every request runs in three contexts:

| context | market, locale | what it exercises |
|---|---|---|
| A | default, en | one candidate per attribute |
| B | germany, de | every value is stored at the context; no fallback is needed |
| C | austria, de-AT | every value falls back (to Germany or the default market, and to `de`/`en`) |

Writes run in context B. What each request does is described in
[benchmark-results.md](benchmark-results.md#requests).

## Results

The table shows full request times in milliseconds (the median), at 1M wines,
in context C. Contexts A and B are close to C, except where noted below.

| request | baseline | JSON | table | shared | variants (JSON) | variants (table) |
|---|---:|---:|---:|---:|---:|---:|
| show a wine (all relations) | 27 | 27 | 34 | 35 | 31 | 36 |
| show a wine in 3 locales | 21 | 21 | 30 | 31 | 26 | 31 |
| create | 23 | 23 | 26 | 29 | 29 | 31 |
| update | 18 | 19 | 23 | 25 | 25 | 28 |
| edit content (5 locales) | 19 | 22 | 26 | 28 | 31 | 35 |
| import 100 wines | 632 | 668 | 902 | 886 | 991 | 1,221 |
| API, 100 wines | 61 | 91 | 102 | 137 | 99 | 113 |
| list 100, filter and sort by plain columns | 290 | 301 | 143 | 184 | 421 | 318 |
| list 100, filters across relations, sorted by name | 386 | 409 | 987 | 1,363 | 352 | 467 |
| list 100, filter and sort by dimensional attributes | 290 | 2,461 | 45,407 | 165,504 | 567 | 480 |
| list 100, text search in name and description | 637 | 28,000 | 24,244 | 70,361 | 1,996 | 1,480 |
| page 5,000 sorted by name (offset 500,000) | 854 | 6,388 | 26,094 | 81,824 | 2,049 | 891 |
| report: wines per brand, by brand name | 280 | 914 | 23,343 | 75,512 | 530 | 362 |
| export 10,000 wines to CSV | 748 | 2,760 | 2,946 | 5,616 | 2,158 | 2,047 |

The listings in the table load their relations eagerly. Writes are measured in
context B. Every read returned the same response with each storage.

**variants** adds resolved variants (`HasVariants`, see
[design/variants.md](design/variants.md)) to JSON storage or to table
storage: fallback is resolved when content is written, and stored per served
context in indexed tables. It serves the
contexts the benchmark reads in (3 markets, 4 locales). `name` and
`bottle_volume` are indexed, `short_description` is copied, and `name` is
required. Its seeding time includes computing every wine's variants (about
480 s with 6 workers).

| | baseline | JSON | table | shared | variants (JSON) | variants (table) |
|---|---:|---:|---:|---:|---:|---:|
| database size | 4.4 GB | 14.2 GB | 17.9 GB | 34.2 GB | 19.7 GB | 23.3 GB |
| seeding 1M wines | 63 s | 163 s | 232 s | 481 s | 643 s | 870 s |

## Findings

**Single records and writes are cheap.** Showing or saving a wine costs
about the same as plain Eloquent with JSON storage (+0–3 ms), and 3–10 ms
more with the table storages, which run a few extra queries (27 instead of
19 for a wine page). This holds at 1M wines because these requests read
rows by key.

**Filtering and sorting by plain columns costs nothing.** The table storages
are even about twice as fast as the baseline here. Their `wines` table holds
no text (0.6 GB against 3.2 GB), so PostgreSQL reads less.

**Filtering, sorting and searching by dimensional attributes is the
bottleneck.** The baseline filters and sorts with indexes, so it answers in
0.3–0.9 s. The package resolves fallback inside the query: for every wine, it
works out which stored value applies at the context, and only then filters or
sorts by it. No index can answer that, so the database reads and resolves the
whole catalog on every request:

- **JSON** resolves inside each row and stays usable: 2.5 s to list by a
  dimensional attribute, 6.4 s for a deep page.
- **Table** has to rank 14 million value rows: 23–45 s.
- **Shared** ranks 94 million value rows: 70–165 s.

Text search with `like '%…%'` can't use an index in any case, but the
baseline scans one value per wine, while the package scans and resolves
about five: 24–70 s instead of 0.6 s.

**Fallback depth barely matters.** Contexts A, B and C differ little: a
listing by dimensional attributes on table storage takes 36 s in A and 45 s in
C. The cost comes from resolving at query time at all, not from how many
candidates a value has.

**PHP's share is modest and grows with the number of models.** Eloquent and
package work on an API page of 100 wines goes from 36 ms to 57 ms (JSON), 67 ms
(table) or 86 ms (shared). For an export of 10,000 wines, it goes from
0.5 s to 1.9–4.5 s, and peak memory from 13 MB to 35–89 MB. Booting the app
stays at 2–7 ms in every case.

**Lazy loading costs more with the table storages.** A list of 100 wines
loading relations lazily takes 0.73 s on the baseline and about 1.2 s on
table and shared storage in contexts B and C, because every lazily loaded
model also loads its values. Eager loading avoids that: it's faster than the
baseline there.

**Size:** JSON storage takes 3.3× the baseline, table 4.1× and shared 7.9×.
Most of that is real content, since the package stores about five locales
where the baseline stores one. Shared storage adds a row, with keys and
indexes, for every single value.

**Resolved variants remove most of the cost of dimensional queries.**
Over table storage, listing by dimensional attributes takes 0.48 s instead of
2.5 s (JSON) and 45 s (table). The deep page takes 0.89 s, as fast as the
baseline. The brand report takes 0.36 s, and the listing by plain columns
0.32 s, both close to the baseline. Search takes 1.5 s instead of 28 s.
Contexts A, B and C take the same time, because nothing is resolved when
reading.

**Variants work best over table storage.** With JSON storage, the authored
values stay in the `wines` row: 11.7 GB against 0.6 GB for table storage. So
every scan or lookup of `wines` reads more, and the same queries take 1.2–2.3×
longer (deep page 2.0 s, listing 0.57 s). What remains of the gap to the
baseline:

- **Counting a page joins tables.** `paginate()` counts the matches. The
  baseline counts one table through an index; variants join `wines` with a
  variants table.
- **Required attributes cost a join.** `#[Required(['name'])]` makes every
  query check that a wine has a name in the context. Sorting by a required
  attribute covers the check with its own join.
- **Search scans the variants table.** `like '%…%'` reads every row of the
  context, like the baseline, but in a second table.

**Lazy loading costs more over table storage.** A listing that loads its
relations lazily runs about 970 queries instead of 570 (over JSON) and takes
1.1–1.3 s, because each lazily loaded brand or place loads its value rows. Eager
loading avoids it.

Writes cost more, for recomputing the affected variants in the same
transaction. Compared with plain Eloquent, creating, updating or editing a
wine costs 8–16 ms more over table storage (6–12 ms over JSON), and an import
of 100 wines 0.4–0.6 s more. A single wine's page costs 4–10 ms more. The variants tables add
5.5 GB at 1M wines for 4 locales and 3 markets.

## What to choose

- **JSON storage** is the best default on PostgreSQL. It costs close to
  nothing for pages, writes and plain listings, and is the only storage
  without variants whose dimensional queries stay in seconds at 1M rows.
- **Add variants over table storage** (`HasTableDimensions` and
  `HasVariants`) when a large catalog filters, sorts or searches by
  dimensional attributes. Such queries get close to plain Eloquent, 2.5–19×
  faster than JSON storage, in every context. Load relations eagerly.
- **Table storage** suits catalogs that are read by key and listed by plain
  columns, or that stay small. At KGM's scale (about 1,000 active wines), a
  dimensional listing takes milliseconds with any storage.
- **Shared storage** is the most flexible, since any model can use it without
  its own table, and the slowest for queries. Use it for small models.

## MySQL and SQLite

Both took far longer than PostgreSQL at 1M wines, so this round reports
PostgreSQL only (variants were measured on PostgreSQL only too):

- **MySQL 8.4** finished the baseline and table cases. Single-wine requests
  and writes were faster than on PostgreSQL (15–21 ms for a wine page), but
  most listings and queries were 2–10× slower. A dimensional listing on table
  storage took 115 s against 45 s, and the brand report 93 s against 23 s.
  JSON storage was much slower still: a listing filtered by plain columns
  alone took 385 s against 0.8 s. InnoDB stores each large JSON column on
  pages of its own (47 KB per wine on disk for 15 KB of content), and its sort
  reads every column of every candidate row. The run was stopped there.
- **SQLite** wasn't measured at 1M wines in this round.

## Reproducing

```sh
docker compose --profile benchmark up -d --wait pgsql18-bench
php benchmarks/bench run --db=pgsql --wines=1000000
php benchmarks/bench report --db=pgsql
```

One case needs up to 35 GB of disk space and seeds in 1–8 minutes. A full run
of the four cases takes about 8 hours, mostly for the slow dimensional queries.
