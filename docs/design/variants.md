# Design: resolved variants

Status: **approved** (2026-12-09). Phase 1 in progress.

## Why

The 1M-wine benchmark ([storage-performance.md](../storage-performance.md))
showed one bottleneck. Filtering, sorting and searching by dimensional
attributes takes 2.5–165 s instead of 0.3–0.9 s, because the package resolves
fallback inside every query, so no index can be used.

Content is written rarely and read constantly. So this design resolves
fallback **when content is written** and stores the result as ordinary
indexed columns. Reads and queries then cost about what plain Eloquent costs,
at any scale and in any language (the Rust and Go ports read plain SQL).

## Goals

- **Dimensional queries use indexes:** `Wine::where('bottle_volume', 750)->orderBy('name')`
  is an indexed join.
- **Reads need no package logic per attribute:** resolved values arrive as
  columns.
- **Strict existence:** a wine without a required value at the context
  doesn't exist there (404, not listed).
- **No hand-written tables.** Every table is derived from the model's
  declarations and managed by `laravel-tipi/db-schema`.
- **The write API stays as it is:** `at()`, `setDimensionalValue()`, the
  relations, validation and locking.

Not a goal: full-text search. `like '%…%'` stays a scan, as in plain Eloquent.
Real search goes through Scout, fed from the variants.

## Concepts

- **Authored values:** what editors entered, sparse, per coordinate. These
  are the source of truth: edit screens, audits and `origin()` read them. In
  phase 1, the existing storages (table, JSON, shared) are the authored
  layer.
- **Dimension set:** the dimensions one attribute varies by: `[locale]`,
  `[market]` or `[market, locale]`. Every attribute belongs to exactly one.
- **Served contexts:** the dimension values the app actually serves,
  declared in config. KGM serves 2 markets × 4 locales.
- **Variant:** for one model, one dimension set and one served context, the
  values a read there shows, with fallback already applied.

## Schema

For this declaration:

```php
#[Dimensional('locale', ['name', 'short_description', 'long_description'])]
#[Dimensional('market', ['bottle_volume', 'media'])]
#[Dimensional(['market', 'locale'], ['bottle_name'])]
#[Indexed(['name', 'bottle_volume'])]
#[Required('locale', ['name'])]
class Wine extends Model implements DimensionalModel { use HasDimensions, HasVariants; }
```

the package derives these tables. Nobody writes them by hand:

```
tipi_dimension_values      id, dimension, value              -- 'locale','de' → 7 (shared by all models)

wine_locale_variants       locale_id, wine_id,
                           name,                              -- copied, indexed (locale_id, name, wine_id)
                           short_description,                 -- copied (short)
                           long_description_src               -- points to the authored value
                           primary key (locale_id, wine_id)

wine_market_variants       market_id, wine_id,
                           bottle_volume,                     -- copied, indexed (market_id, bottle_volume, wine_id)
                           media_src                          -- the coordinate media resolves to
                           primary key (market_id, wine_id)

wine_market_locale_variants market_id, locale_id, wine_id, bottle_name
                           primary key (market_id, locale_id, wine_id)
```

Four rules keep the tables small and fast:

1. **One table per dimension set, not per full context.** `name` gets one
   row per locale, never a copy for every market.
2. **Copy short values, point to long ones.** Columns whose cast is a
   string, number, boolean, date or enum are copied, so they can be indexed.
   Text and JSON columns aren't: the variant stores where the value comes from (`*_src`), and
   the read fetches it from the authored layer by exact key, with no
   fallback. Long texts are never duplicated. This can be overridden per
   attribute with `#[Copied]` or `#[Pointed]`.
3. **Relations store their resolved coordinate** (`media_src`), and the
   pivot is read at exactly that coordinate. Pivots are never copied.
4. **Integer coordinates.** Dimension values get integer ids, so indexes and
   joins stay small.

`#[Indexed]` adds a composite index `(context ids…, attribute, model key)` on the
attribute's variants table. This serves both filtering and sorting within a
context.

### Size

Variant rows per dimension set = models × the set's served contexts. Only
short columns and pointers are stored:

- KGM (1,000 wines, 2 markets, 4 locales): about 1,000 × (4 + 2 + 8) =
  14,000 small rows, under 2 MB.
- 1M wines with 25 locales and 20 markets: about 25M + 20M + (served
  market–locale pairs × 1M) rows. That's roughly 5–10 GB, and declaring only
  the pairs actually served keeps it there.

## Reads

A global scope joins the variants of the current context for every
dimension set the model has:

```sql
select wines.*, lv.name, lv.short_description, lv.long_description_src, mv.bottle_volume, mv.media_src, mlv.bottle_name
from wines
join wine_locale_variants lv        on lv.wine_id = wines.id and lv.locale_id = 7
join wine_market_variants mv        on mv.wine_id = wines.id and mv.market_id = 3
left join wine_market_locale_variants mlv on mlv.wine_id = wines.id and mlv.market_id = 3 and mlv.locale_id = 7
```

- **Required sets use an inner join,** the others a left join. A wine
  without a German name has no `de` row, so it isn't listed, and route model
  binding returns 404, with no extra logic.
- **`where`, `orderBy`, `whereIn` and `groupBy` on dimensional attributes**
  are rewritten to the variant column (`lv.name`). That turns them into
  indexed lookups.
- **Pointed values** (long texts) are loaded after the query, in one keyed
  query per page, like eager loading: `where id in (…)` on the authored
  layer. A listing that never shows `long_description` can skip that with
  `withoutPointed()`.
- **Relations** read the pivot at `media_src`: one plain eager query, with
  no ranking subquery.
- **Another context, explicitly:** `Dimensions::within([...], fn () => …)`
  and `$wine->in(['locale' => 'fr'])->name` read that context's variants.

**A context that isn't served** (an undeclared locale): by default it
throws `UnservedContextException`. A config option instead falls back to
today's read-time resolution against the authored layer. That's slow at
scale but always correct, and useful for previews.

## Writes: the materializer

Writes go to the authored layer exactly as now. When the model is saved, in
the same transaction:

1. **Changed authored coordinates** are collected per dimension set: which
   attributes changed, and at which coordinates.
2. **Affected contexts:** a coordinate X affects the served contexts whose
   fallback chain contains X. This map (coordinate → contexts) is computed
   once from the config and cached. For KGM, a write at the default market
   affects at most 2 contexts.
3. **Recompute** each affected variant row for that one model: walk the
   context's chain over the model's authored values (already loaded for the
   write), and take the first value found. Only the changed attributes are
   recomputed.
4. **Upsert** the rows. **Delete** the rows where a `#[Required]` attribute
   no longer resolves.

Cost per write: a few upserts, bounded by the number of affected contexts.
Concurrent writers are serialized by the same row lock that the authored
write already takes (`lockDimensionalValuesForUpdate()`).

**Creating** a model materializes every served context of each of its
dimension sets. **Deleting** cascades through foreign keys. **Soft deletes**
keep the variants, and the model's own scope still filters them out.

### Structural changes

These are:

- a newly served locale or market;
- an edited fallback chain or market tree;
- a newly declared attribute, `#[Indexed]` or `#[Required]`.

They make every variant stale. The package stores a fingerprint of the
structure and compares it on boot (cached), and in `schema:status`.
`php artisan content-dimensions:rebuild {model?}` rebuilds the variants. It
runs in the queue in chunks, builds a new generation and swaps it in, so
reads never see a half-built state. Until the rebuild finishes, reads of the
stale model keep using the old generation, and a warning is logged.

Writes that bypass Eloquent (raw queries, imports through `DB::table`)
don't update variants. `rebuild --model=Wine --ids=…` repairs them.

## Generated tables

All tables above derive from the model's attributes: columns from the casts,
keys from the model, indexes from `#[Indexed]`. Nobody writes them.

db-schema compiles tables from schema classes. So, when a `schema:*`
command resolves db-schema's registry, the package generates each variants
table's schema class from the model's declarations into
`storage/framework/tipi-schemas` (as Laravel compiles Blade views), requires
it and registers it. The file names carry a hash of the declarations, so a
changed declaration gives a new class, and nothing can drift. db-schema then
validates, diffs and migrates the tables like any other, with no change to
db-schema. Nothing is generated at request time: reads and writes never need
the schema classes.

## Developer API

```php
// Declarations: existing #[Dimensional], plus:
#[Indexed(['name', 'bottle_volume'])]       // an index per attribute, within each context
#[Required('locale', ['name'])]             // no name in a locale → the model doesn't exist there
class Wine extends Model implements DimensionalModel
{
    use HasDimensions, HasVariants;          // HasVariants: opt-in, per model
}

// config/tipi/content-dimensions.php
'served' => [
    'market' => ['global', 'russia'],
    'locale' => ['en', 'ka', 'ru', 'de'],
    // optional: only these market × locale pairs
    'pairs' => [['global', 'en'], ['global', 'ka'], ['russia', 'ru'], /* … */],
],

// Reads: plain Eloquent
Wine::where('bottle_volume', 750)->orderBy('name')->paginate(100);
$wine->name;

// Writes: unchanged
$wine->at(['market' => 'russia', 'locale' => 'ru'])->bottle_name = 'Бордо';
$wine->save();                                // variants update in the same transaction

// Edit screens
$wine->origin('bottle_name');                 // Coordinate: where the read value comes from
$wine->authored('bottle_name');               // every value actually entered, by coordinate
```

## Plan

1. **Phase 1, variants over the existing storages:** the variant tables,
   the materializer, the global scope and query rewriting, pointed values,
   relations, `#[Indexed]` and `#[Required]`, rebuilds, and the generated
   schema classes. Tested on SQLite, MySQL and
   PostgreSQL.
2. **Phase 2, benchmark:** a fifth case, "variants", in the same 1M-wine
   PostgreSQL run, compared with the baseline.
3. **Phase 3, decided on phase 2's results:** integer-keyed authored tables
   split per dimension set as a new storage. Make variants the default and
   retire read-time fallback in queries (kept only for unserved contexts).

## Decisions

Approved on 2026-12-09:

1. Reading at an unserved context throws `UnservedContextException`. A
   config option falls back to read-time resolution instead.
2. Pointed values load in a second keyed query per page.
3. Copy or point is decided by cast, with `#[Copied]` and `#[Pointed]`
   overrides.
4. While a rebuild runs, reads keep using the old generation.
5. Schema classes are generated from the declarations, with no change to
   db-schema.
6. The names are `HasVariants`, `#[Indexed]`, `#[Required]`, the `served`
   config key and `*_src` columns.

## As built (phase 1, so far)

Built and tested on SQLite, MySQL and PostgreSQL: the variants tables,
generated schemas, the materializer, reads, the required scope, queries and
`content-dimensions:rebuild`. It differs from the plan above in these
points:

- **Every attribute has a pointer** (`*_src`), and reads always go through
  it: the value is read from the storage at exactly that coordinate, typed as
  usual. Copied columns exist only for queries. JSON storage has no casts
  for its values, so copying for reads couldn't keep their types.
- **Copy or point:** attributes in `#[Indexed]` or `#[Copied]` are copied, the
  rest only pointed. A copied column's type comes from a cast given in
  the declaration (`#[Indexed(['volume' => 'integer'])]`), then from table
  storage's row model, then `string(255)`. A cast can't tell how long a
  string is, so it couldn't decide this alone.
- **Rows only where something resolves:** a missing row reads as no
  values. A row is written only when an attribute resolves and every
  required one does.
- **Configuration:** `variants.models` (the HasVariants models),
  `variants.served`, `variants.unserved`, `variants.schema_path` and
  `variants.dimension_values_table`. `#[Required(['name'])]` takes only
  attribute names.
- **Rebuilds** replace each chunk of models in one transaction, so a model's
  variants are never half-written. While a rebuild runs, models not rebuilt
  yet keep their previous variants; there is no generation swap yet.
- **Loading per batch:** the models one query fetched load their variants
  together, at the first read of a dimensional attribute (one query per
  variants table, plus the stored values at exactly the pointed
  coordinates for table and shared storage). A model fetched alone
  (`find()`, a lazily loaded `belongsTo`) resolves its loaded values at read
  time instead, which costs fewer queries. Both read the same values.
- **Filters use `exists` subqueries** on the variants table, so they work
  inside nested and `or` groups, and the database can drive them from the
  attribute's index. **Sorting joins** the variants table (once per table and
  context), selecting the model's own columns.
- **Relations keep resolving at read time** (the ranked subquery). One
  stored coordinate per relation can't represent `images()` and `videos()`,
  constrained views of `media()` that fall back separately. Relation loading
  wasn't a bottleneck in the benchmark. `belongsTo` reads its key through
  the variants.

Out-of-date detection is built: `content-dimensions:rebuild` records a
fingerprint of each model's structure (its tables, the served values, and
every attribute's candidates at every served context), and
`content-dimensions:status` compares it with the current one.

Not built yet:

- `pluckDimensional()` and `selectDimensional()` through variants (they
  resolve at query time);
- the generation swap for rebuilds.

Phase 2 results (1M wines, PostgreSQL; see
[storage-performance.md](../storage-performance.md)): dimensional listings
take 0.57 s against 2.5 s (JSON) and 0.29 s (baseline), search 2.0 s against
28 s, and deep pages 2.0 s against 6.4 s. Over table storage (a
0.6 GB `wines` table instead of 11.7 GB), listings take 0.48 s, deep pages
0.89 s (the baseline: 0.85 s), the brand report 0.36 s and search 1.5 s.
What remains is page counts over joins and the required-attribute check.

The benchmark case (phase 2) is `variants`: JSON storage plus variants,
serving markets default, germany and austria and locales en, de, de-AT and
fr (the contexts the benchmark reads in).

## Later

Deferred on 2026-12-10: none of these change the developer API, and at
KGM's size (about 1,000 wines) they would save milliseconds and megabytes.
The estimates are for 1M wines on PostgreSQL, variants over table storage.

| change | estimated effect |
|---|---|
| integer pointers instead of coordinate keys in `*_src` | variants tables 5.5 → about 3.3 GB |
| page counts without the sort join; a cheaper required check | dimensional listing 480 → 300–350 ms; plain listing 318 → about 290 ms |
| batched lazy loading of value rows (table storage) | lazy listings about 970 → 570 queries |
| bulk rebuilds | 1M wines about 10 → 2–4 minutes |
| trigram (PostgreSQL) or full-text indexes on copied columns, or Scout | search 1.5 s → 50–150 ms |
| JSON authored values in a separate table | about 3 GB smaller than table storage, with its speed |
| generation swap for rebuilds | reads never mix old and new variants |
| `pluckDimensional()`, `selectDimensional()` through variants | indexed instead of resolved at query time |
| MySQL and SQLite benchmark runs with variants | measurements |

