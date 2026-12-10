# Design: dimensional states

Status: **withdrawn** (2026-12-10). Not to be built.

The user's reasoning: dimensions mean *different content*, not the same
content in another form. An update for the USA market is simply the USA's
content, and nothing derived from it goes stale. "Outdated" only makes sense
where one value is a translation of another, which is the locale
relationship Translations owns. So editorial states stay in Translations,
per locale, on top of this package. What this package does cover:
`hasDimensionalValue()`, `resolveDimensionalValue()->isFallback()` and
`missingDimensionalValues()` (whether a coordinate has its own value), and
`getDimensionalChanges()` (what a save changed, for applications to react
to).

The original draft follows, for reference.

## Why

Content that varies by dimensions has an editorial life: the Georgian text
is outdated since the English changed, Russia's bottle names are in
review, Austria has drafts not yet published. Translations keeps this per
locale (`HasTranslationStates`). This package should keep it per coordinate,
for any dimension, so Translations, KGM and others build on one
implementation.

## The rule

**A state belongs to one exact coordinate,** and describes the values stored
there: `locale:de`, `market:russia`, `locale:de|market:germany`. It never
covers the coordinates that fall back to it. A German page for the German
market therefore has up to three states: `locale:de` (the name),
`market:germany` (the volume) and `locale:de|market:germany` (the bottle
name), one per kind of value it shows.

A state holds:

- **outdated:** since when (null: up to date);
- **status:** an application enum (draft, in review, approved), optional;
- **sources:** per attribute, what the stored value was made from (a
  fingerprint of the source text, a revision): any JSON;
- **drafts:** per attribute, an unpublished value and its source. Never
  read: not by attribute access, fallback, queries, serialization or
  variants.

## Storage

One package table, declared with laravel-tipi/db-schema like the shared
table:

```
dimensional_states:  id, owner_type, owner_id, coordinate,
                     status, outdated_at, sources (json), drafts (json),
                     created_at, updated_at
                     unique (owner_type, owner_id, coordinate)
```

`owner_id` follows `polymorphic.key_type`. States are deleted with the model,
and kept on soft delete. Configuration: `states.register_schema`,
`states.model` (to change the table or connection), `states.status_enum`.

## API

The `at()` scope names the coordinate. The values given are exactly the
state's coordinate.

```php
class Wine extends Model implements DimensionalModel
{
    use HasTableDimensions, HasDimensionalStates;
}

$state = $wine->at(locale: 'de')->state();         // ?DimensionalState: status, outdatedAt(), sources, drafts
$wine->at(locale: 'de')->isOutdated();

$wine->at(market: 'russia')->markOutdated();
$wine->at(market: 'russia')->markCurrent();
$wine->at(locale: 'de')->setStatus(Review::Approved);

$wine->at(locale: 'ka')->setDraft('description', $partial, source: $fingerprints);
$wine->at(locale: 'ka')->getDraft('description');
$wine->at(locale: 'ka')->forgetDraft('description');
$wine->at(locale: 'ka')->publishDrafts();          // drafts become values (with their sources) in the save

$wine->at(locale: 'ka')->setSource('description', $fingerprints);
$wine->at(locale: 'ka')->getSource('description');

$wine->save();                                      // state changes are written by save(), in its transaction
```

**Marking the others outdated.** After an edit at a coordinate, the
coordinates made from it are outdated:

```php
$wine->markOtherStatesOutdated(from: ['locale' => 'en']);                                 // de, ka…
$wine->markOtherStatesOutdated(from: ['locale' => 'en', 'market' => 'default'], across: 'locale');
```

"Other" means the coordinates with **the same dimensions** as `from` that
have values or a state, and differ from it:

- without `across`, in any of its dimensions: `locale:en` marks
  `locale:de` and `locale:ka`;
- with `across`, only in that dimension: from `locale:en|market:default`
  across `locale`, it marks `locale:de|market:default` and
  `locale:ka|market:default`, but not `locale:en|market:russia`. Russia's
  English bottle name wasn't translated from the default market's; it's
  its own.

Translations' `markOtherTranslationsOutdated('en')` is the first form.

**Queries**, for "what needs work" listings:

```php
Wine::query()->whereDimensionalOutdated(['locale' => 'ka'])->get();
Wine::query()->whereDimensionalStatus(['locale' => 'de'], Review::InReview)->get();
Wine::query()->whereHasDimensionalDrafts(['locale' => 'ka'])->get();
```

## Kept in sync on save

As in Translations:

- A coordinate whose values changed is marked **current**: someone just
  edited it.
- A value changed without a new source **forgets its old source**, so
  imports never inherit a fingerprint recorded for another text.
- A coordinate that lost all its values **loses its state**, unless it has
  drafts or a status.
- An already outdated coordinate keeps the time it became outdated.

With the other write helpers:

- `copyDimensionalValues()`: the targets' values changed, so they are
  current. Sources and drafts are not copied: they described the source
  coordinate's text.
- `inheritDimensionalValues()`: the coordinate lost its values, so it loses
  its state, unless it has drafts or a status.
- `rename-value`: states move with the values. With `--merge`, the target's
  state wins.

## Open questions for review

1. **Pending or immediate.** Translations writes `markOutdated()` and
   `setStatus()` at once, but drafts and sources on `save()`. Proposed: every
   state change is pending and written by `save()`, in its transaction, like
   values and relation writes. That's one rule, and atomic with the edit
   that caused it.
2. **Keep a state without values when it has a status?** Translations drops
   it unless it has drafts. Proposed: keep it when it has a status too, since
   "approved: intentionally empty" is meaningful.
3. **Automatic outdating.** Proposed: none. The application calls
   `markOtherStatesOutdated()`, because only it knows which edits are
   source edits (a typo fix may not be).
4. **Naming:** `HasDimensionalStates`, `DimensionalState`, the
   `dimensional_states` table, `markOtherStatesOutdated()`, `across:`.
