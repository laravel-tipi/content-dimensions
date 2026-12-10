# Dimensional relations

A relation can vary by dimensions, as attributes do. For example, a wine's
media can differ per market: Germany shows its own images, and Austria falls
back to Germany's or the default market's.

## Declaring a relation

Name the relation method in the same `#[Dimensional]` attribute as the
attributes, and build it with the `dimensional*()` counterpart of Eloquent's
method. The arguments are the same as Eloquent's.

```php
#[Dimensional('market', ['bottle_volume', 'media', 'prices'])]
class Wine extends Model implements DimensionalModel
{
    use HasDimensions;

    public function media(): BelongsToMany
    {
        return $this->dimensionalBelongsToMany(Media::class)->withPivot('collection', 'sort_order');
    }

    public function prices(): HasMany
    {
        return $this->dimensionalHasMany(Price::class);
    }
}
```

A declared name counts as a relation when the method is public and has a
relation return type. Declaring a relation that isn't built with a
`dimensional*()` method, or building one that isn't declared, throws an
`InvalidDimensionalModelException`.

## Where the coordinate is stored

Each row of the relation carries a `coordinate` column: on the pivot, on the
related table, or on one table of a through relation.

| relation | factory | coordinate column on |
|---|---|---|
| belongsToMany | `dimensionalBelongsToMany()` | the pivot (include it in the pivot's unique key) |
| morphToMany, morphedByMany | `dimensionalMorphToMany()`, `dimensionalMorphedByMany()` | the pivot |
| hasMany, hasOne | `dimensionalHasMany()`, `dimensionalHasOne()` | the related table |
| morphMany, morphOne | `dimensionalMorphMany()`, `dimensionalMorphOne()` | the related table |
| hasManyThrough, hasOneThrough | `dimensionalHasManyThrough()`, `dimensionalHasOneThrough()` | the far table, or the through table with `coordinateOn: 'through'` |
| belongsTo | `dimensionalBelongsTo()` | none: the foreign key is a dimensional attribute |
| morphTo | `dimensionalMorphTo()` | none: the type and id columns are dimensional attributes |

`belongsTo` and `morphTo` aren't declared as relations. Their foreign key
(`importer_id`), or their type and id columns (`sponsor_type`, `sponsor_id`,
with the same dimensions), are declared as attributes instead, and the
relation reads them with fallback:

```php
#[Dimensional('market', ['importer_id'])]
class Wine extends Model implements DimensionalModel
{
    public function importer(): BelongsTo
    {
        return $this->dimensionalBelongsTo(Importer::class);
    }
}
```

## Reading: whole-set fallback

A relation reads the rows of the **first coordinate in the fallback chain
that has any rows**. Sets aren't merged: if Germany has two images, Austria
shows those two, not Germany's plus the default market's.

```php
$wine->media;                                     // at the current context
$wine->media()->at(['market' => 'austria'])->get();
Dimensions::within(['market' => 'germany'], fn () => $wine->media);
```

- **The relation's own constraints take part.** `images()` defined as
  `media()->wherePivot('collection', 'images')` falls back on its own,
  separately from `videos()`.
- **For `hasMany`,** the coordinate is chosen among all of the parent's
  related rows.
- **Eager loading** (`with('media')`, `load()`) works as in Eloquent, with
  one query per relation for all the models.
- **A loaded relation remembers its coordinate.** When it's read in another
  context, it's loaded again (lazily, so `Model::preventLazyLoading()`
  reports it).
- **`has()`, `whereHas()` and `withCount()`** count the rows at the resolved
  coordinate. `morphTo` can't be queried for existence and throws a
  `LogicException`.

## Writing

Writes go to the write coordinate: the one given with `at()`, with the
current context filling in the rest, as the relation's dimensions allow.

```php
$wine->media()->at(['market' => 'germany'])->attach($media, ['collection' => 'images']);
$wine->media()->at(['market' => 'germany'])->sync([$a->id, $b->id]);
$wine->prices()->at(['market' => 'germany'])->create(['amount' => 1200]);
$wine->importer()->at(['market' => 'russia'])->associate($importer);
$wine->save();
```

- `attach`, `detach`, `sync`, `updateExistingPivot` and the pivot queries
  only touch the rows at the write coordinate.
- `create`, `make`, `save` and `forceCreate` on `hasMany`-style relations
  set the related row's coordinate.
- `associate` and `dissociate` on `belongsTo` and `morphTo` write the
  dimensional foreign key at the coordinate. Save the model as usual.

## Explicitly empty sets

By default, a coordinate without rows falls back. To make a market show
**no** media instead of inheriting, turn on empty markers:

```php
public function media(): BelongsToMany
{
    return $this->dimensionalBelongsToMany(Media::class)->withEmptyMarkers();
}
```

```php
$wine->media()->at(['market' => 'russia'])->sync([]);    // Russia shows no media
$wine->media()->at(['market' => 'russia'])->attach($m);  // the marker goes away
$wine->media()->at(['market' => 'russia'])->inherit();   // falls back again
```

The marker is a pivot row whose related key is NULL, so that pivot column
must be nullable. Equality constraints of the relation (`wherePivot('collection',
'images')`) are copied into the marker, so `images()` and `videos()` can be
emptied separately. Markers exist for pivot relations only. `hasMany`-style
relations don't support them yet.

## Performance

A dimensional relation picks its coordinate in SQL, in a correlated
subquery per parent. That's cheap when loading the relations of a page of
models. Filtering a large table with `whereHas()` on a dimensional
relation resolves it for every row, like filtering by a dimensional
attribute (see [storage-performance.md](storage-performance.md)).
