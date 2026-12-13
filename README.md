# Content Dimensions

Eloquent attributes and relations whose values vary by dimensions such as
locale and market, with fallback across dimensions.

```php
#[Dimensional('locale', ['name', 'description', 'bottle_name'])]
#[Dimensional('market', ['bottle_volume', 'bottle_name'])]       // bottle_name varies by both
class Wine extends Model implements DimensionalModel
{
    use HasTableDimensions;
}

$wine->name;                     // the current locale's name, else its fallbacks'
$wine->bottle_volume;            // the current market's volume, else its parent market's

Wine::query()->whereDimensional('bottle_volume', '=', 750)->orderByDimensional('name')->get();
```

A dimension is anything values vary by: a locale (`de-AT → de → en`), a
market tree (`austria → dach → europe → default`), a channel. The package
knows nothing about them; your application describes each one with a small
class.

- **Three storages** with the same API: a value table per model, JSON
  columns, or one shared table.
- **Fallback across dimensions** in a configurable order, per class or per
  attribute.
- **Queries** that filter and sort by the value a read shows, with fallback.
- **Dimensional relations** of every kind: a market's own media, falling
  back to its parent market's.
- **Resolved variants (experimental)**: fallback resolved when content is
  written, so queries on large catalogs use ordinary indexes.

Requires PHP 8.5, Laravel 13, and laravel-tipi/db-schema 0.2 (it declares
the package's tables). It's tested on SQLite (3.37 or later), MySQL 8.4 and
PostgreSQL 15 and 18.

## Installation

```sh
composer require laravel-tipi/content-dimensions
php artisan vendor:publish --tag=content-dimensions-config
```

The configuration is published to `config/tipi/content-dimensions.php`.

## Dimensions

A dimension implements `Contracts\Dimension`: its key, the current value, and
the values to try when nothing is stored at a value.

```php
use Tipi\ContentDimensions\Contracts\Dimension;

final class LocaleDimension implements Dimension
{
    public function key(): string
    {
        return 'locale';
    }

    public function current(): string
    {
        return app()->getLocale();
    }

    /** de-AT → [de, en] */
    public function fallbacks(string $value): array
    {
        return match ($value) {
            'de-AT', 'de-CH' => ['de', 'en'],
            'en' => [],
            default => ['en'],
        };
    }

    public function within(string $value, Closure $callback): mixed
    {
        $previous = app()->getLocale();
        app()->setLocale($value);

        try {
            return $callback();
        } finally {
            app()->setLocale($previous);
        }
    }

    /** Whether $wine->name = '…' may write at the current locale. */
    public function allowsImplicitWrites(): bool
    {
        return true;
    }
}
```

Register the dimensions and the order in which they give way:

```php
// config/tipi/content-dimensions.php
'dimensions' => [MarketDimension::class, LocaleDimension::class],

// Every market in the current locale, then the next locale.
'fallback_order' => ['market', 'locale'],
```

Dimensions are resolved from the container, once per request or job, so
they may read request-scoped state (the current locale, the visitor's
market). A dimension that implements `Contracts\ValidatesValues` also
rejects unknown values.

A dimension that implements `Contracts\ListsValues` lists its values with
labels, for interfaces that let people choose one (a market picker in an
editor, say):

```php
final class MarketDimension implements Dimension, ListsValues
{
    public function label(): string
    {
        return __('Market');
    }

    public function values(): array   // in display order
    {
        return ['default' => __('All markets'), 'russia' => __('Russia')];
    }

    // ...
}

Dimensions::values('market');   // ['default' => 'All markets', 'russia' => 'Russia'], or null when it can't list them
```

## Declaring a model

List the attributes per dimension. An attribute listed under several
dimensions varies by all of them:

```php
use Tipi\ContentDimensions\Attributes\Dimensional;
use Tipi\ContentDimensions\Concerns\HasTableDimensions;
use Tipi\ContentDimensions\Contracts\DimensionalModel;

#[Dimensional('locale', ['name', 'description', 'bottle_name'])]
#[Dimensional('market', ['bottle_volume', 'bottle_name'])]
class Wine extends Model implements DimensionalModel
{
    use HasTableDimensions;
}
```

Packages can wrap a fixed dimension in an attribute of their own, such as
`#[Translatable(['name'])]`, by extending `Dimensional`.

To override the configured order, use `#[FallbackOrder(['locale', 'market'])]`,
for the whole class or for some attributes (`attributes: ['bottle_name']`).
To change how chains combine into candidates, use `#[FallbackResolver(...)]`.

## Storages

Pick one trait per model. They behave the same; they differ in where the
values live and how queries perform (see
[docs/storage-performance.md](docs/storage-performance.md)).

| storage | trait | values live in |
|---|---|---|
| table | `HasTableDimensions` | a table per model, one row per coordinate |
| JSON | `HasJsonDimensions` | a JSON column per attribute on the model's table |
| shared | `HasSharedTableDimensions` | one table for every model, one row per value |

**Table storage** reads a row model named after the model
(`WineDimensionalValue`), whose table has the model's foreign key, a
`coordinate` string column, one column per dimensional attribute, and a
unique index on the foreign key and `coordinate`. The row model's casts type
the values.

```php
class WineDimensionalValue extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['bottle_volume' => 'integer'];
    }
}
```

**JSON storage** needs a nullable JSON column per dimensional attribute on
the model's own table, holding `{"locale:en": "Saperavi", "locale:de":
"Saperawi"}`. Don't cast these columns.

**Shared storage** uses the package's `dimensional_values` table. Set
`shared.register_schema` to `true` and run `php artisan schema:generate`
(laravel-tipi/db-schema) to create it; `polymorphic.key_type` sets the
owner key type.
Models delete their values themselves. After deleting models without
Eloquent (query builder deletes, raw SQL), run
`php artisan content-dimensions:prune-orphans` (or schedule it) to delete
the values left behind.

## Reading

```php
$wine->name;                                        // current context, with fallback
$wine->toArray();                                   // dimensional attributes included

$wine->at(locale: 'de')->name;                      // another context, with fallback
$wine->getDimensionalValue('name', ['locale' => 'de']);           // exactly there, no fallback
$wine->getDimensionalValue('name', ['locale' => 'de'], fallback: true);

$value = $wine->resolveDimensionalValue('name', ['locale' => 'de-AT']);
$value->value;                                      // "Saperawi"
$value->source;                                     // the coordinate it came from: locale:de
$value->isFallback();

$wine->getDimensionalValues();                      // everything stored, by coordinate

Dimensions::within(['market' => 'austria'], fn () => $wine->bottle_volume);
```

Coordinates are written as keys such as `locale:de|market:germany`.

`fallback` also takes the dimensions to fall back across; the others keep
their value. English in Russia, falling back across markets but never to
another language:

```php
$wine->getDimensionalValue('bottle_name', ['locale' => 'en', 'market' => 'russia'], fallback: ['market']);
$wine->resolveDimensionalValue('bottle_name', ['locale' => 'en'], fallback: ['market'])->source;   // locale:en|market:default
```

Dimensions the attribute doesn't vary by are ignored, and an unregistered
one throws `DimensionNotFoundException`. The query scopes take it too.
Resolved variants hold full-fallback results, so reads and queries with a
partial fallback use the storage.

## Writing

```php
$wine->name = 'Saperavi';                            // at the current context, if implicit writes are allowed
$wine->at(locale: 'de')->name = 'Saperawi';
$wine->setDimensionalValue('bottle_name', ['market' => 'russia', 'locale' => 'ru'], 'Бордо');
$wine->forgetDimensionalValue('name', ['locale' => 'de']);        // falls back again
$wine->fillDimensionalValues([
    'locale:en' => ['name' => 'Saperavi'],
    'locale:de|market:germany' => ['bottle_name' => 'Bordeaux'],
]);
$wine->save();                                       // model and values in one transaction
```

For forms and APIs, values can also come keyed by attribute, and one
attribute's values can be replaced as a whole:

```php
$wine->fillDimensionalAttributes([
    'name'          => ['locale:en' => 'Saperavi', 'locale:de' => 'Saperawi'],
    'bottle_volume' => ['market:default' => 750],
]);
$wine->syncDimensionalValues('name', ['locale:en' => 'Saperavi']);   // other locales' names are forgotten
$wine->getDimensionalValuesOf('name');                               // the same shape back
```

Dimensional pivot relations can be filled before saving. `save()` writes them
in its transaction, together with the model and its values:

```php
$wine->fill($columns)
    ->fillDimensionalAttributes($values)
    ->fillDimensionalRelations(['media' => ['market:default' => [1, 2], 'market:russia' => []]])
    ->save();
```

To start one context from another, or reset one so it falls back again:

```php
$wine->copyDimensionalValues(from: ['locale' => 'de'], to: ['locale' => 'de-AT'], relations: true)->save();
$wine->at(market: 'austria')->inheritAll()->save();                  // values and pivot relations there
$wine->media()->at(['market' => 'austria'])->copyFrom(['market' => 'germany']);
```

A value counts as "at" a context when its coordinate has all the given
values: `['locale' => 'de']` covers `name` at `locale:de` and `bottle_name`
at `locale:de|market:germany` alike. Values already at the target are kept,
unless you pass `overwrite: true`.

After a save, `getDimensionalChanges()` tells what it wrote, as coordinate →
attribute → [before, after]. "saved" listeners see it too, for audit logs,
search indexes and caches. To find what's still missing,
`missingDimensionalValues('name', [['locale' => 'ka'], ['locale' => 'de']])`
returns the contexts without a value of their own.

A dimension that doesn't allow implicit writes (a market, say) makes every
write name its value explicitly; otherwise `ImplicitWriteNotAllowedException`
is thrown.

To read, decide and write without losing concurrent updates:

```php
$wine->lockDimensionalValuesForUpdate(function (Wine $wine): void {
    $wine->at(locale: 'de')->name = $wine->at(locale: 'en')->name.' (DE)';
});
```

Validate a `fillDimensionalValues()` payload's shape with the
`DimensionalValues` rule, and its values with wildcard rules:

```php
'values' => ['required', new DimensionalValues(Wine::class)],
'values.*.name' => ['nullable', 'string', 'max:255'],
```

## Renaming a dimension value

When a market or locale is renamed or merged, move everything stored at the
old value:

```sh
php artisan content-dimensions:rename-value market dach-old dach --model="App\Models\Wine"
```

It checks every model first, and stops without changing anything if values
exist at both values, unless `--merge` keeps those at the new value.
`--dry-run` only reports. Values and pivot relation rows move, and variants
follow. Other relations' coordinate columns are listed for you to update.

## Querying

The scopes compare the value a read shows (with fallback) unless you pass
`fallback: false`, or the dimensions to fall back across
(`fallback: ['market']`):

```php
Wine::query()
    ->whereDimensional('bottle_volume', '=', 750)
    ->whereDimensionalIn('bottle_name', ['Bordeaux', 'Burgundy'])
    ->whereDimensional('name', 'like', 'Sap%', at: ['locale' => 'de'])
    ->orderByDimensional('name')
    ->get();

Wine::query()->whereHasDimensionalValue('name', ['locale' => 'ka']);   // stored exactly there
Wine::query()->pluckDimensional('name');                               // key => value
Wine::query()->selectDimensional('name', as: 'display_name');
Wine::query()->withDimensionalValues()->get();                         // eager load the values reads need
```

Querying a dimensional attribute as a column (`where('name', …)`) throws
`DimensionalColumnQueryException`, since it would read the storage, not the
value.

## Relations

Relations can vary by dimensions too. A market can have its own media, and
markets without any fall back to their parent's:

```php
#[Dimensional('market', ['media'])]
class Wine extends Model implements DimensionalModel
{
    public function media(): BelongsToMany
    {
        return $this->dimensionalBelongsToMany(Media::class);
    }
}
```

Every relation kind is supported. See
[docs/dimensional-relations.md](docs/dimensional-relations.md).

## Resolved variants (experimental)

Fallback is resolved when a query runs, so on large catalogs, filtering and
sorting by dimensional attributes can't use indexes: seconds or minutes at
a million rows. `HasVariants` resolves fallback when content is written
instead. For every context the application serves, it stores what a read
there shows, in tables derived from the model's declarations.

```php
#[Indexed(['name', 'bottle_volume' => 'integer'])]   // filtered and sorted by: copied and indexed
#[Copied(['short_description' => 'string:500'])]    // copied, not indexed (string:500: a longer column)
#[Required(['name'])]                                // no name in a locale → the wine doesn't exist there
class Wine extends Model implements DimensionalModel
{
    use HasTableDimensions, HasVariants;
}
```

```php
// config/tipi/content-dimensions.php
'variants' => [
    'models' => [Wine::class],
    'served' => ['market' => ['global', 'russia'], 'locale' => ['en', 'ka', 'ru', 'de']],
],
```

- `php artisan schema:generate` creates and changes the variants tables.
- Saves update the affected variants in the same transaction.
- Reads and the query scopes above use the variants. At a million wines,
  dimensional listings went from 2.5–45 s to about 0.5 s, close to plain
  Eloquent.
- With `#[Required]`, queries don't find a model where its required values
  are missing, so route model binding returns 404.
- Reading at a context that isn't served throws `UnservedContextException`,
  unless `variants.unserved` is `"resolve"`.
- After changing the served values, a fallback chain or the declarations,
  run `php artisan content-dimensions:rebuild`. Also run it after writing
  values without Eloquent. `php artisan content-dimensions:status` tells
  whether a rebuild is needed: run it when deploying.

Variants store each context's fallback once, so a dimension's fallbacks
must be the same wherever a read happens. A dimension whose fallbacks vary
by context implements `Contracts\ContextualFallbacks`, and
`content-dimensions:status` warns about models with variants that use it.

The API may still change. See [docs/design/variants.md](docs/design/variants.md).

## Building on this package

Packages that add data of their own to dimensional models (Translations'
editorial states, say) can take part in the save lifecycle. A trait of the
package adds any of these methods to the model, and they are called when
present:

| method | called |
|---|---|
| `hasPendingDimensionalExtensionWrites(): bool` | by `save()`: true opens its transaction even when no value changed. The lock refuses to start while it's true |
| `dimensionalExtensionSnapshot(): mixed` | before `save()` and the lock begin |
| `restoreDimensionalExtensions(mixed $snapshot)` | with that snapshot when they fail: make pending again what was pending |
| `dimensionalValuesWrittenExtension(array $changes)` | once the values are written, before "created"/"updated" listeners (coordinate key → attribute → value, null: forgotten) |
| `writeDimensionalExtensions()` | in the save's transaction, once the model is saved |
| `reloadDimensionalExtensionsForUpdate()` | by `lockDimensionalValuesForUpdate()`, after the values are reloaded |
| `dimensionalExtensionRowRelations(): list<string>` | relations whose rows are deleted with the model (not on soft delete) and left out of replicas |

Before writing rows of its own, an extension calls
`lockDimensionalOwnerOrFail()` (the model's row is locked, or the write
fails as a foreign key would) and `ensureDimensionalConnection()`.

## Performance

At a few thousand rows, any storage answers in milliseconds. For large
catalogs, see [docs/storage-performance.md](docs/storage-performance.md),
measured with a production-like Laravel application at a million wines.
In short: JSON storage is the simplest fast default; table storage with
variants keeps dimensional queries close to plain Eloquent. Load relations
eagerly in any case.

## Testing

```sh
composer check                # formatting, static analysis, SQLite
composer test                 # SQLite
docker compose up -d --wait   # MySQL 8.4, PostgreSQL 15 and 18
composer test:mysql
composer test:pgsql
composer test:pgsql18
composer test:sqlite337       # SQLite 3.37, in Docker
```

## License

MIT. See [LICENSE](LICENSE).
