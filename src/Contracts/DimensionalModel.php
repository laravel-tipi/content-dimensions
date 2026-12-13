<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Contracts;

use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Tipi\ContentDimensions\Coordinate;
use Tipi\ContentDimensions\DimensionalScope;
use Tipi\ContentDimensions\ModelDimensions;
use Tipi\ContentDimensions\Relations\DimensionalRelation;
use Tipi\ContentDimensions\ResolvedValue;

/**
 * A model with dimensional attributes. Implemented by the storage traits
 * (Concerns\HasTableDimensions).
 *
 * Coordinates are given as dimension => value arrays or Coordinate
 * objects. Dimensions an attribute varies by that are left out follow the
 * context; for writes, only dimensions that allow implicit writes may be
 * left out.
 */
interface DimensionalModel
{
    public function getModelDimensions(): ModelDimensions;

    /**
     * @return list<string>
     */
    public function getDimensionalAttributes(): array;

    public function isDimensionalAttribute(string $attribute): bool;

    /**
     * The model seen at the given values: $wine->at(market: 'germany')->volume.
     *
     * @param  array<string, string>|Coordinate|string  ...$at  Named values, or one array or Coordinate.
     * @return DimensionalScope<Model&DimensionalModel>
     */
    public function at(array|Coordinate|string ...$at): DimensionalScope;

    /**
     * The value stored exactly at the coordinate (including unsaved
     * changes), or with fallback. Null when missing.
     *
     * @param  array<string, string>|Coordinate  $at
     * @param  bool|list<string>  $fallback
     */
    public function getDimensionalValue(string $attribute, array|Coordinate $at = [], bool|array $fallback = false): mixed;

    /**
     * @param  array<string, string>|Coordinate  $at
     * @param  bool|list<string>  $fallback
     */
    public function getDimensionalValueOrFail(string $attribute, array|Coordinate $at = [], bool|array $fallback = false): mixed;

    /**
     * @param  array<string, string>|Coordinate  $at
     * @param  bool|list<string>  $fallback
     */
    public function resolveDimensionalValue(string $attribute, array|Coordinate $at = [], bool|array $fallback = true): ResolvedValue;

    /**
     * @param  array<string, string>|Coordinate  $at
     */
    public function hasDimensionalValue(string $attribute, array|Coordinate $at = []): bool;

    /**
     * Every value, including unsaved changes: coordinate key => attribute => value.
     *
     * @return array<string, array<string, mixed>>
     */
    public function getDimensionalValues(): array;

    /**
     * Unsaved changes: coordinate key => attribute => value (null removes it).
     *
     * @return array<string, array<string, mixed>>
     */
    public function getDirtyDimensionalValues(): array;

    /**
     * Set a value (null removes it) for the next save.
     *
     * @param  array<string, string>|Coordinate  $at
     */
    public function setDimensionalValue(string $attribute, array|Coordinate $at, mixed $value): static;

    /**
     * @param  array<string, string>|Coordinate  $at
     */
    public function forgetDimensionalValue(string $attribute, array|Coordinate $at): static;

    /**
     * Set values by full coordinate key: ['locale:de|market:germany' => ['bottle_name' => ...]].
     *
     * @param  array<string, array<string, mixed>>  $values
     */
    public function fillDimensionalValues(array $values): static;

    /**
     * One attribute's values, as stored and changed: coordinate key => value.
     *
     * @return array<string, mixed>
     */
    public function getDimensionalValuesOf(string $attribute): array;

    /**
     * The contexts, of those given, where the attribute has no value of its
     * own.
     *
     * @param  iterable<array<string, string>|Coordinate>  $contexts
     * @return list<Coordinate>
     */
    public function missingDimensionalValues(string $attribute, iterable $contexts): array;

    /**
     * What the last save wrote: coordinate key => attribute => [before, after].
     *
     * @return array<string, array<string, array{0: mixed, 1: mixed}>>
     */
    public function getDimensionalChanges(): array;

    /**
     * Values keyed by attribute, then coordinate key; merges.
     *
     * @param  array<string, array<string, mixed>>  $attributes
     */
    public function fillDimensionalAttributes(array $attributes): static;

    /**
     * Replace one attribute's values: the coordinates given are set, the
     * others forgotten.
     *
     * @param  array<string, mixed>  $values  Coordinate key => value.
     */
    public function syncDimensionalValues(string $attribute, array $values): static;

    /**
     * Copy the values stored at one context to another.
     *
     * @param  array<string, string>|Coordinate  $from
     * @param  array<string, string>|Coordinate  $to
     * @param  list<string>|null  $attributes
     */
    public function copyDimensionalValues(array|Coordinate $from, array|Coordinate $to, ?array $attributes = null, bool $overwrite = false, bool $relations = false): static;

    /**
     * Forget everything stored exactly at a context, so reads there fall back.
     *
     * @param  array<string, string>|Coordinate  $at
     */
    public function inheritDimensionalValues(array|Coordinate $at): static;

    /**
     * Dimensional pivot relations to sync when the model is saved: relation
     * => coordinate key => related ids.
     *
     * @param  array<string, array<string, array<array-key, mixed>>>  $relations
     */
    public function fillDimensionalRelations(array $relations): static;

    /**
     * Read, decide and write without lost updates.
     *
     * @template TReturn
     *
     * @param  Closure(static): TReturn  $callback
     * @return TReturn
     */
    public function lockDimensionalValuesForUpdate(Closure $callback): mixed;

    /**
     * Remember the coordinate a dimensional relation was loaded at.
     *
     * @internal Called by dimensional relations.
     */
    public function rememberDimensionalRelation(string $key, DimensionalRelation $relation): void;

    /**
     * SQL yielding the attribute's value at the current coordinate, with
     * fallback, typed as a key.
     *
     * @param  Builder<*>  $query
     * @return array{0: string, 1: list<mixed>}
     *
     * @internal Used by dimensional belongs-to relations.
     */
    public function dimensionalKeyExpression(Builder $query, string $attribute, bool $integer): array;
}
