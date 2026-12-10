# Benchmarks

What the package costs a real application: the catalog KGM needs, served by
a Laravel application without the package (the **baseline**) and with each
of its storages (**table**, **json**, **shared**), on PostgreSQL, MySQL and
SQLite, with a million wines. Results: `docs/benchmark-results.md`.

## The application

`app/` is a Laravel 13 application as `laravel new` creates it, plus the
catalog's routes and models (`src/`). Every request goes through what a
production request does:

- the web middleware: encrypted cookies, a database session, CSRF;
- authentication (the user is loaded from the session);
- a permission check (the user's permissions through their roles);
- application settings, through the database cache;
- the visitor's market and locale (`?market=`, `?locale=`).

Configuration and routes are cached, as a deployment does; `APP_DEBUG` is off.
With the package, its providers are registered as package discovery would; the
baseline does not have the package.

## The catalog

Wines have 29 strings, 8 integers, a flag and 6 timestamps; a brand, grape
varieties (a pivot with the percentage), a region and an appellation (places:
countries → regions → appellations), six users (created by … deleted by), and
images, videos and files (a pivot by collection).

In the package's cases, 20 attributes are dimensional:

- **locale**: name, oak_details, winemakers_notes, eye, nose, palate, body,
  finish, ageing_potential, perceived_acidity, perceived_tannins,
  food_pairings, short_description, long_description;
- **market**: bottle_volume, gross_weight;
- **market × locale**: bottle_type, bottle_shape, bottle_name, bottle_closure;

and the names of brands, grape varieties and places vary by locale. The other
columns are the same in every case. The baseline stores one value per
attribute (the default market's, in English) and indexes what the listings
filter and sort on (name, bottle_volume); the package's cases have the
indexes the package asks for.

Markets are a tree of 20 (default → regions → sub-regions → countries), locales
40 (de-AT → de → en); see `src/Catalog.php`. The data (`src/Database/Generator.php`)
is the same in every case and every run:

- locale attributes in English and German always, and 0–6 other locales;
- market attributes in the default market and Germany always, other markets
  sometimes;
- market × locale attributes in (default, en) and (germany, de) always, other
  markets in their own locales sometimes;
- nothing in DACH, Austria or de-AT, so reads there always fall back;
- about 2.5 KB of text per locale (long_description 800–1,500 characters).

At a million wines: 14 million value rows (table storage), 95 million (shared
storage).

## The requests

Reads run in three contexts:

- **A** (default market, English): one candidate per attribute;
- **B** (Germany, German): every value is stored at the context;
- **C** (Austria, Austrian German): every value falls back (12 candidates for
  market × locale attributes).

| request | what it does |
|---|---|
| list flat | 100 published wines filtered by status, flag and vintage, sorted by date; with the total |
| list dimensional | 750 ml wines (bottle_volume) sorted by name |
| list search | a text search in name and short_description |
| list complex | dimensional and column filters, grape names (dimensional, through the pivot), the region's country, wines with images; sorted by name |
| lazy / eager | the rows' relations loaded per row, or with the wines (`with()` and `withDimensionalValues()`) |
| api 100 | 100 wines with their relations, serialized by Eloquent (`toArray()`) |
| show | a wine with every relation |
| show 3 locales | a wine shown in English, German and French |
| report brands | the 20 brands with the most 750 ml wines |
| deep page | 100 wines sorted by name, half way through the catalog |
| export 10k | 10,000 wines as CSV, in chunks of 1,000 |
| create | a wine with content in 3 locales and 2 markets, grapes, media |
| import 100 | 100 such wines in one transaction |
| update | the edit form of the current context |
| edit content | content in 5 locales and 3 markets at once |
| delete, restore, force delete | |

Writes run in context B. Each run of a request uses another page or wine, the
same ones in every case; responses are compared across storages (they must be
equal).

## How it measures

Each request runs in a new process forked from the runner, as PHP-FPM serves
a request: compiled code is shared (OPcache on, timestamps not checked, no
JIT), nothing else is. The runner never loads Laravel; it sets up the request
as the web server does and collects what the probe (`src/Measure/Probe.php`)
measured:

| metric | what it is |
|---|---|
| full | the whole request: autoloader, application, booting, handling, sending, terminating |
| boot | autoloader, creating and bootstrapping the application (configuration, providers) |
| handle | the request without booting |
| app | handle minus data: middleware (session, user, permissions, settings), routing, validation, response |
| data | the controller's database and Eloquent work |
| db | the data's queries: running them and fetching the rows (Laravel's query time) |
| eloquent | data minus db: building queries, hydrating, relations, reading attributes, serializing; with the package, its work |
| db_other | the request's other queries (session, user, permissions, cache) |
| queries | per request, and in the data |
| memory | the peak above the phase's start |
| +pkg | the case minus the baseline: what the package costs |

Each request runs once to warm up, then up to 50 times within a time budget
(at least 3); medians, p95, p99, min and max are kept. The database's own
memory is not measured: its client library allocates outside PHP's memory
manager on PostgreSQL.

## Running it

The database servers are those of `compose.yaml`'s `benchmark` profile, sized
like production servers for this catalog (it does not fit in memory). Run one
at a time:

    docker compose --profile benchmark up -d --wait pgsql18-bench
    php benchmarks/bench run --db=pgsql --wines=1000000
    php benchmarks/bench report

`run` sets up, measures and drops each case in turn, so the database holds one
case at a time (up to about 33 GB: shared storage on PostgreSQL). Seeding
stops when less than 8 GB of disk is free. Steps can also run alone:

    php benchmarks/bench setup --db=pgsql --case=table --wines=1000000
    php benchmarks/bench measure --db=pgsql --case=table [--scale=0.2] [--only=regex]
    php benchmarks/bench request --db=pgsql --case=table --path=/wines/7 --query='market=austria&locale=de-AT'
    php benchmarks/bench drop --db=pgsql

`--scale` multiplies the runs and time budgets; `--db=sqlite` uses a file in
`benchmarks/.data`.
