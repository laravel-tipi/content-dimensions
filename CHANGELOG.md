# Changelog

All notable changes to this package are documented here. The package follows semantic versioning; before 1.0, minor versions may break the API.

## 0.3.0 (unreleased)

### Added

- `Contracts\ListsValues`, optional for dimensions: their label and their values with labels, in display order, for interfaces that let people choose one. `DimensionRegistry::values($key)` (and `Dimensions::values()`) returns them, or null for a dimension that can't list them.
- **Fallback across chosen dimensions:** `fallback` also takes a list of dimensions (`fallback: ['market']`), which fall back while the others keep their value. Reads (`getDimensionalValue()`, `getDimensionalValueOrFail()`, `at()->get()`), `resolveDimensionalValue()` and `at()->resolve()`, which gain a `fallback` parameter (true by default), and every query scope that takes `fallback`. Dimensions the attribute doesn't vary by are ignored; an unregistered one throws `DimensionNotFoundException`. Reads and queries of `HasVariants` models with a partial fallback use the storage, since variants hold full-fallback results.
- `ModelDimensions::fallbackOf()` normalizes such a list for an attribute, and `ModelDimensions::candidates()` takes the dimensions to fall back across.

### Changed

- `MissingDimensionalValueException::$fallback` is `bool|list<string>`: the dimensions that fell back, when a list was given.
- `DimensionalModel::getDimensionalValue()`, `getDimensionalValueOrFail()` and `resolveDimensionalValue()` take `bool|array $fallback`. Implementations of the contract outside this package's trait must widen theirs.

## 0.2.21

### Changed

- `MissingDimensionalValueException`, `AttributeNotDimensionalException` and `DimensionalLockException` are no longer `final`, so packages built on this one can throw their own subclasses (Translations' `MissingTranslationException`, say), and code catching either type catches both.

## 0.2.2 and 0.2.1

Tagged on 0.2.0's code by mistake: identical to 0.2.0. Use 0.2.21.

## 0.2.0

### Added

- **Extension hooks** for packages built on this one (Translations' states, say): optional methods on the model that take part in the save lifecycle. They write rows in the save's transaction, see what values were written, reload in `lockDimensionalValuesForUpdate()`, restore pending work after a failure, and delete their rows with the model. See "Building on this package" in the README.
- `php artisan content-dimensions:prune-orphans` deletes shared storage values whose model was deleted without Eloquent. `--pretend` only counts them.
- `Contracts\ContextualFallbacks`, optional for dimensions whose fallbacks differ by context. `content-dimensions:status` warns about models with variants that use one, since variants store the fallback of the context that wrote them.

## 0.1.0

The first release.

### Added

- **Dimensional attributes.** Eloquent attributes whose values vary by dimensions such as locale and market (`#[Dimensional]`), read with fallback across dimensions in a configurable order (`fallback_order`, `#[FallbackOrder]`) and by pluggable candidate resolvers (`#[FallbackResolver]`). Implicit reads and writes (`$wine->name`), explicit ones (`$wine->at(...)`, `getDimensionalValue()`, `setDimensionalValue()`, `resolveDimensionalValue()`), and `within()` contexts.
- **Three storages:** table storage (a value table per model, `HasTableDimensions`), JSON storage (a JSON column per attribute, `HasJsonDimensions`) and shared storage (one table for every model, `HasSharedTableDimensions`), with the same API and the same results.
- **Queries:** `whereDimensional()`, `whereDimensionalIn()`, `orderByDimensional()`, `pluckDimensional()`, `selectDimensional()` and the like, with or without fallback, and eager loading of exactly the values reads need (`withDimensionalValues()`).
- **Dimensional relations:** every Eloquent relation kind can vary by dimensions (`dimensionalBelongsToMany()`, `dimensionalHasMany()`, `dimensionalBelongsTo()`, `dimensionalMorphTo()`, the through relations and the rest), with whole-set fallback and explicitly empty sets (`withEmptyMarkers()`). See [docs/dimensional-relations.md](docs/dimensional-relations.md).
- **Resolved variants (experimental):** `HasVariants` resolves fallback when content is written and stores, for every served context, what a read there shows, in indexed tables derived from the model's declarations (`#[Indexed]`, `#[Copied]`, `#[Required]`). Dimensional queries then use indexes, and `#[Required]` makes a model exist only where it has its required values. `content-dimensions:rebuild` and `content-dimensions:status` keep variants current. See [docs/design/variants.md](docs/design/variants.md).
- **Write helpers:** `fillDimensionalAttributes()` (values keyed by attribute), `syncDimensionalValues()` (replace one attribute's values), `copyDimensionalValues()` (start one context from another), `inheritDimensionalValues()` and `at()->inheritAll()` (reset a context), `fillDimensionalRelations()` (pivot relations written by `save()` in its transaction), and pivot relations' `copyFrom()`. Reading helpers: `getDimensionalValuesOf()`, `missingDimensionalValues()` and `getDimensionalChanges()` (what the last save wrote).
- `php artisan content-dimensions:rename-value` moves values and pivot relation rows from one value of a dimension to another.
- Writes in the model's save transaction, lost-update protection (`lockDimensionalValuesForUpdate()`), validation rules, and guards against querying dimensional attributes as columns.
- Tables declared with laravel-tipi/db-schema: the shared table and every variants table are created and changed by `php artisan schema:generate`.
- Tested on SQLite (and 3.37), MySQL 8.4 and PostgreSQL 15 and 18, and checked by PHPStan at level 8 (`composer analyse`). A production-like benchmark at 1M rows: see [docs/storage-performance.md](docs/storage-performance.md).
