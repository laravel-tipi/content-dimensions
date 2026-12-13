<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Concerns;

use BackedEnum;
use Closure;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use InvalidArgumentException;
use LogicException;
use Stringable;
use Throwable;
use Tipi\ContentDimensions\Contracts\DimensionalModel;
use Tipi\ContentDimensions\Coordinate;
use Tipi\ContentDimensions\DimensionalScope;
use Tipi\ContentDimensions\DimensionRegistry;
use Tipi\ContentDimensions\Exceptions\DimensionalLockException;
use Tipi\ContentDimensions\Exceptions\InvalidCoordinateException;
use Tipi\ContentDimensions\Exceptions\InvalidDimensionalModelException;
use Tipi\ContentDimensions\Exceptions\MissingDimensionalValueException;
use Tipi\ContentDimensions\ModelDimensions;
use Tipi\ContentDimensions\Relations\DimensionalBelongsToMany;
use Tipi\ContentDimensions\Relations\DimensionalMorphToMany;
use Tipi\ContentDimensions\ResolvedValue;
use Tipi\ContentDimensions\Support\DeclarationReader;
use Tipi\ContentDimensions\Support\DimensionalColumnGuard;
use Tipi\ContentDimensions\Variants\ModelVariants;

/**
 * Storage-independent behavior of dimensional attributes. Use a storage
 * trait (HasTableDimensions), which adds the storage.
 *
 * Values are kept by coordinate key ("locale:de|market:germany"); an
 * attribute is only ever stored at coordinates of exactly its own
 * dimensions.
 *
 * @mixin Model
 *
 * @phpstan-require-implements DimensionalModel
 */
trait HasDimensions
{
    use HasDimensionalRelations;

    /**
     * Changes not written yet: coordinate key => attribute => value (null
     * removes). Protected, so it survives PHP serialization.
     *
     * @var array<string, array<string, mixed>>
     */
    protected array $dimensionalChanges = [];

    /**
     * The changes the current save writes. Set once "creating" or
     * "updating" listeners have run, kept until the save syncs the
     * model's original attributes, like dirty columns.
     *
     * @var array<string, array<string, mixed>>|null
     */
    private ?array $dimensionalWrite = null;

    /**
     * Whether $dimensionalWrite has been written.
     */
    private bool $dimensionalWriteStored = false;

    /**
     * Dimensional attributes changed by the last update: attribute => true.
     *
     * @var array<string, true>
     */
    protected array $changedDimensionalAttributes = [];

    /**
     * Changes written by the save() calls in progress, to make pending
     * again if their transaction fails.
     *
     * @var list<array<string, array<string, mixed>>>
     */
    private array $dimensionalWriteLog = [];

    private int $dimensionalSaveDepth = 0;

    /**
     * Relation writes performed by the save() calls in progress, to queue
     * again if their transaction fails.
     *
     * @var list<list<array{0: string, 1: string, 2: mixed, 3?: mixed, 4?: bool}>>
     */
    private array $dimensionalRelationWriteLog = [];

    /**
     * The stored values the write in progress replaces: coordinate key =>
     * attribute => value (null: none).
     *
     * @var array<string, array<string, mixed>>
     */
    private array $dimensionalWriteBefore = [];

    /**
     * What the last save wrote: coordinate key => attribute => [before,
     * after] (null: no value). Protected, so it survives serialization.
     *
     * @var array<string, array<string, array{0: mixed, 1: mixed}>>
     */
    protected array $lastDimensionalChanges = [];

    /**
     * Whether the save in progress inserted the model's row, which its
     * transaction then holds locked.
     */
    private bool $dimensionalOwnerInserted = false;

    /**
     * Whether the save in progress holds the model's row locked already.
     */
    private bool $dimensionalOwnerLocked = false;

    /*
     | Storage primitives, implemented by the storage traits.
     */

    /**
     * The stored value, ignoring unsaved changes. Null when missing.
     *
     * @internal
     */
    abstract protected function storedDimensionalValue(string $attribute, string $coordinate): mixed;

    /**
     * Every stored non-null value, ignoring unsaved changes.
     *
     * @return array<string, array<string, mixed>> coordinate key => attribute => value
     *
     * @internal
     */
    abstract protected function storedDimensionalValues(): array;

    /**
     * Prepare the model row for the changes, after "creating" or
     * "updating" listeners ran and before the row is written.
     *
     * @param  array<string, array<string, mixed>>  $changes
     *
     * @internal
     */
    abstract protected function prepareDimensionalWrite(array $changes): void;

    /**
     * Write the changes once the model row is written, before "created"
     * or "updated" listeners run.
     *
     * @param  array<string, array<string, mixed>>  $changes
     *
     * @internal
     */
    abstract protected function writeDimensionalValues(array $changes): void;

    /**
     * Eager load what reads at the given values need.
     *
     * @param  Builder<static>  $query
     * @param  non-empty-list<array<string, string>|Coordinate>  $at
     *
     * @internal
     */
    abstract protected function eagerLoadDimensionalValues(Builder $query, array $at): void;

    /**
     * The relations whose rows hold this model's values, deleted with the
     * model.
     *
     * @return list<string>
     *
     * @internal
     */
    abstract protected function dimensionalRowRelations(): array;

    /**
     * Read the stored values again with locking reads, replacing what the
     * model loaded. Called with the model's row locked, in a transaction.
     *
     * @internal
     */
    abstract protected function reloadDimensionalValuesForUpdate(): void;

    /**
     * SQL that yields the attribute's value at the first candidate that
     * has one, NULL when none has, with its bindings.
     *
     * @param  Builder<static>  $query
     * @param  non-empty-list<string>  $candidates  Coordinate keys, in order.
     * @return array{0: string, 1: list<mixed>}
     *
     * @internal
     */
    abstract protected function dimensionalValueSql(Builder $query, string $attribute, array $candidates): array;

    /**
     * A condition comparing a value from dimensionalValueSql().
     *
     * @param  Builder<static>  $query
     * @param  array{0: string, 1: list<mixed>}  $value
     * @return array{0: string, 1: list<mixed>}
     *
     * @internal
     */
    abstract protected function compareDimensionalSql(Builder $query, array $value, string $operator, string|int|float $operand): array;

    /**
     * ORDER BY expressions for a value from dimensionalValueSql(), missing
     * values last.
     *
     * @param  Builder<static>  $query
     * @param  array{0: string, 1: list<mixed>}  $value
     * @return array{0: string, 1: list<mixed>}
     *
     * @internal
     */
    abstract protected function orderDimensionalSql(Builder $query, array $value, string $direction): array;

    /**
     * The value at the first candidate that has one, per model: key =>
     * value, typed like model reads.
     *
     * @param  Builder<static>  $query
     * @param  non-empty-list<string>  $candidates
     * @return Collection<array-key, mixed>
     *
     * @internal
     */
    abstract protected function pluckDimensionalValues(Builder $query, string $attribute, array $candidates, string $key): Collection;

    /**
     * A condition testing whether a value from dimensionalValueSql() is (or
     * is not) one of the operands. A missing value matches neither.
     *
     * @param  Builder<static>  $query
     * @param  array{0: string, 1: list<mixed>}  $value
     * @param  non-empty-list<string|int|float>  $operands
     * @return array{0: string, 1: list<mixed>}
     *
     * @internal
     */
    abstract protected function compareDimensionalInSql(Builder $query, array $value, array $operands, bool $not): array;

    /**
     * Add the value at the first candidate that has one as the column $as,
     * typed like model reads once the models are fetched.
     *
     * @param  Builder<static>  $query
     * @param  non-empty-list<string>  $candidates
     *
     * @internal
     */
    abstract protected function selectDimensionalValue(Builder $query, string $attribute, array $candidates, string $as): void;

    /**
     * Whether the attribute's data is available for serialization (for
     * example, not left out by a select()).
     *
     * @internal
     */
    abstract protected function dimensionalValueIsLoaded(string $attribute): bool;

    /**
     * A value from dimensionalValueSql() as a key: typed like an integer or
     * string key column, to compare with one. Storages whose values are
     * columns of their own type need nothing.
     *
     * @param  array{0: string, 1: list<mixed>}  $value
     * @return array{0: string, 1: list<mixed>}
     *
     * @internal
     */
    protected function dimensionalKeySql(Builder $query, array $value, bool $integer): array
    {
        return $value;
    }

    /**
     * SQL yielding the attribute's value at the current coordinate (with
     * fallback), typed as a key: what dimensional belongsTo relations
     * compare with the related key.
     *
     * @param  Builder<*>  $query
     * @return array{0: string, 1: list<mixed>}
     *
     * @internal
     */
    public function dimensionalKeyExpression(Builder $query, string $attribute, bool $integer): array
    {
        if (($target = $this->dimensionalVariantTarget($attribute, [], true)) !== null) {
            return app(ModelVariants::class)->valueSql($this, $query, $attribute, $target);
        }

        return $this->dimensionalKeySql($query, $this->dimensionalQueryValue($query, $attribute, [], true), $integer);
    }

    /**
     * Rejects queries that use a dimensional attribute as a column.
     */
    public static function bootHasDimensions(): void
    {
        static::addGlobalScope(new DimensionalColumnGuard);
    }

    /*
     | Declaration
     */

    public function getModelDimensions(): ModelDimensions
    {
        return app(DimensionRegistry::class)->model(static::class);
    }

    /**
     * @return list<string>
     */
    public function getDimensionalAttributes(): array
    {
        return array_keys(DeclarationReader::of(static::class)->attributes);
    }

    public function isDimensionalAttribute(string $attribute): bool
    {
        return isset(DeclarationReader::of(static::class)->attributes[$attribute]);
    }

    /*
     | Implicit attribute access
     */

    /**
     * Dimensional attributes resolve at the current coordinate, with
     * fallback.
     */
    public function getAttribute($key): mixed
    {
        if (is_string($key) && isset(DeclarationReader::of(static::class)->attributes[$key])) {
            return $this->readDimensionalValue($key, $this->getModelDimensions()->coordinate($key));
        }

        return parent::getAttribute($key);
    }

    /**
     * Assigning a dimensional attribute writes at the current coordinate,
     * if every dimension of the attribute allows implicit writes.
     */
    public function setAttribute($key, $value): mixed
    {
        if (is_string($key) && isset(DeclarationReader::of(static::class)->attributes[$key])) {
            return $this->changeDimensionalValue($key, $this->getModelDimensions()->writeCoordinate($key)->key(), $value);
        }

        return parent::setAttribute($key, $value);
    }

    /**
     * Dimensional attributes serialize like $model->name: the current
     * coordinate, with fallback. $hidden and $visible apply as usual.
     *
     * @return array<string, mixed>
     */
    public function attributesToArray(): array
    {
        $attributes = parent::attributesToArray();

        foreach (array_keys($this->getArrayableItems(DeclarationReader::of(static::class)->attributes)) as $attribute) {
            if ($this->dimensionalValueIsLoaded($attribute)) {
                $attributes[$attribute] = $this->getAttribute($attribute);
            } else {
                unset($attributes[$attribute]);
            }
        }

        return $attributes;
    }

    /*
     | Explicit reading
     */

    public function at(array|Coordinate|string ...$at): DimensionalScope
    {
        if (count($at) === 1 && array_key_exists(0, $at) && ! is_string($at[0])) {
            $at = $at[0];
        }

        return new DimensionalScope($this, app(DimensionRegistry::class)->coordinate($at));
    }

    /**
     * @param  bool|list<string>  $fallback
     */
    public function getDimensionalValue(string $attribute, array|Coordinate $at = [], bool|array $fallback = false): mixed
    {
        $dimensions = $this->getModelDimensions();
        $coordinate = $dimensions->coordinate($attribute, $at);
        $fallback = $dimensions->fallbackOf($attribute, $fallback);

        // Variants hold full-fallback results: a partial fallback reads the
        // storage.
        return $fallback === true
            ? $this->readDimensionalValue($attribute, $coordinate)
            : $this->findDimensionalValue($attribute, $coordinate, $fallback)[1];
    }

    /**
     * @param  bool|list<string>  $fallback
     */
    public function getDimensionalValueOrFail(string $attribute, array|Coordinate $at = [], bool|array $fallback = false): mixed
    {
        $dimensions = $this->getModelDimensions();
        $coordinate = $dimensions->coordinate($attribute, $at);
        $fallback = $dimensions->fallbackOf($attribute, $fallback);

        [$source, $value] = $this->findDimensionalValue($attribute, $coordinate, $fallback);

        if ($source === null) {
            throw new MissingDimensionalValueException(static::class, $this->getKey(), $attribute, $coordinate->key(), $fallback);
        }

        return $value;
    }

    /**
     * @param  bool|list<string>  $fallback
     */
    public function resolveDimensionalValue(string $attribute, array|Coordinate $at = [], bool|array $fallback = true): ResolvedValue
    {
        $dimensions = $this->getModelDimensions();
        $coordinate = $dimensions->coordinate($attribute, $at);

        [$source, $value] = $this->findDimensionalValue($attribute, $coordinate, $dimensions->fallbackOf($attribute, $fallback));

        return new ResolvedValue($attribute, $coordinate, $source, $value);
    }

    public function hasDimensionalValue(string $attribute, array|Coordinate $at = []): bool
    {
        return $this->getDimensionalValue($attribute, $at) !== null;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function getDimensionalValues(): array
    {
        $values = $this->storedDimensionalValues();

        foreach ($this->dimensionalChanges as $coordinate => $changes) {
            foreach ($changes as $attribute => $value) {
                if ($value === null) {
                    unset($values[$coordinate][$attribute]);
                } else {
                    $values[$coordinate][$attribute] = $value;
                }
            }

            if (($values[$coordinate] ?? []) === []) {
                unset($values[$coordinate]);
            }
        }

        return self::sortDimensionalValues($values);
    }

    /**
     * One attribute's values, as stored and changed: coordinate key =>
     * value. The shape syncDimensionalValues() takes.
     *
     * @return array<string, mixed>
     *
     * @throws AttributeNotDimensionalException
     */
    public function getDimensionalValuesOf(string $attribute): array
    {
        $this->getModelDimensions()->dimensionsOf($attribute);
        $values = [];

        foreach ($this->getDimensionalValues() as $coordinate => $attributes) {
            if (array_key_exists($attribute, $attributes)) {
                $values[$coordinate] = $attributes[$attribute];
            }
        }

        return $values;
    }

    /**
     * The contexts, of those given, where the attribute has no value of its
     * own (it falls back there): which locales still lack a name.
     *
     * @param  iterable<array<string, string>|Coordinate>  $contexts
     * @return list<Coordinate> The attribute's coordinates at those contexts.
     *
     * @throws AttributeNotDimensionalException
     */
    public function missingDimensionalValues(string $attribute, iterable $contexts): array
    {
        $missing = [];

        foreach ($contexts as $at) {
            $coordinate = $this->getModelDimensions()->coordinate($attribute, $at);

            if ($this->findDimensionalValue($attribute, $coordinate, false)[0] === null) {
                $missing[$coordinate->key()] = $coordinate;
            }
        }

        return array_values($missing);
    }

    /**
     * What the last save wrote: coordinate key => attribute => [before,
     * after], null meaning no value. Empty when the last save wrote no
     * values. "Before" is the value this copy of the model held.
     *
     * @return array<string, array<string, array{0: mixed, 1: mixed}>>
     */
    public function getDimensionalChanges(): array
    {
        return self::sortDimensionalValues($this->lastDimensionalChanges);
    }

    /**
     * Like getDirty(), it still includes the changes a save is writing
     * while its "created", "updated" and "saved" listeners run.
     *
     * @return array<string, array<string, mixed>>
     */
    public function getDirtyDimensionalValues(): array
    {
        return self::sortDimensionalValues(
            self::mergeDimensionalChanges($this->dimensionalWrite ?? [], $this->dimensionalChanges),
        );
    }

    /*
     | Writing
     */

    public function setDimensionalValue(string $attribute, array|Coordinate $at, mixed $value): static
    {
        return $this->changeDimensionalValue($attribute, $this->getModelDimensions()->writeCoordinate($attribute, $at)->key(), $value);
    }

    public function forgetDimensionalValue(string $attribute, array|Coordinate $at): static
    {
        return $this->setDimensionalValue($attribute, $at, null);
    }

    /**
     * Every coordinate and attribute is checked before anything changes.
     *
     * @param  array<string, array<string, mixed>>  $values
     */
    public function fillDimensionalValues(array $values): static
    {
        $dimensions = $this->getModelDimensions();
        $registry = app(DimensionRegistry::class);
        $changes = [];

        foreach ($values as $key => $attributes) {
            $coordinate = $registry->coordinate(Coordinate::fromKey((string) $key));

            if (! is_array($attributes)) {
                throw new InvalidArgumentException("Values at [{$key}] must be an array of attribute values.");
            }

            foreach ($attributes as $attribute => $value) {
                $attribute = (string) $attribute;

                if (! $dimensions->isCoordinateOf($attribute, $coordinate)) {
                    throw InvalidCoordinateException::mismatch(static::class, $attribute, $coordinate->key(), $dimensions->dimensionsOf($attribute));
                }

                $changes[] = [$attribute, $coordinate->key(), $value];
            }
        }

        foreach ($changes as [$attribute, $coordinate, $value]) {
            $this->changeDimensionalValue($attribute, $coordinate, $value);
        }

        return $this;
    }

    /**
     * Values keyed by attribute, then coordinate key: the shape form fields
     * produce. Like fillDimensionalValues(), it merges, and checks every
     * value before changing anything.
     *
     *     $wine->fillDimensionalAttributes(['name' => ['locale:en' => 'Saperavi', 'locale:de' => 'Saperawi']]);
     *
     * @param  array<string, array<string, mixed>>  $attributes
     */
    public function fillDimensionalAttributes(array $attributes): static
    {
        $values = [];

        foreach ($attributes as $attribute => $coordinates) {
            if (! is_array($coordinates)) {
                throw new InvalidArgumentException("Values of [{$attribute}] must be an array keyed by coordinate.");
            }

            foreach ($coordinates as $coordinate => $value) {
                $values[(string) $coordinate][(string) $attribute] = $value;
            }
        }

        return $this->fillDimensionalValues($values);
    }

    /**
     * Replace one attribute's values: the coordinates given are set, every
     * other coordinate of the attribute is forgotten. What an edit form that
     * shows all of an attribute's values submits.
     *
     *     $wine->syncDimensionalValues('name', ['locale:en' => 'Saperavi', 'locale:de' => 'Saperawi']);
     *
     * @param  array<string, mixed>  $values  Coordinate key => value.
     *
     * @throws AttributeNotDimensionalException
     */
    public function syncDimensionalValues(string $attribute, array $values): static
    {
        $this->fillDimensionalAttributes([$attribute => $values]);
        $kept = array_map(fn (string $key): string => app(DimensionRegistry::class)->coordinate(Coordinate::fromKey($key))->key(), array_map(strval(...), array_keys($values)));

        foreach (array_keys($this->getDimensionalValuesOf($attribute)) as $coordinate) {
            if (! in_array($coordinate, $kept, true)) {
                $this->changeDimensionalValue($attribute, $coordinate, null);
            }
        }

        return $this;
    }

    /**
     * Copy the values stored at one context to another: start Austrian
     * German from German. Each value stored at a coordinate with all of
     * $from's values is copied to that coordinate with $to's values
     * instead, so ['locale' => 'de'] copies name (locale:de) and
     * bottle_name (locale:de|market:*) alike. Values already at the
     * target are kept unless $overwrite. With $relations, dimensional
     * pivot relations are copied too, when the model is saved.
     *
     *     $wine->copyDimensionalValues(from: ['locale' => 'de'], to: ['locale' => 'de-AT'])->save();
     *
     * @param  array<string, string>|Coordinate  $from
     * @param  array<string, string>|Coordinate  $to  The same dimensions as $from.
     * @param  list<string>|null  $attributes  Null for every dimensional attribute.
     */
    public function copyDimensionalValues(array|Coordinate $from, array|Coordinate $to, ?array $attributes = null, bool $overwrite = false, bool $relations = false): static
    {
        $registry = app(DimensionRegistry::class);
        $from = $registry->coordinate($from);
        $to = $registry->coordinate($to);

        if ($from->isEmpty() || $from->dimensions() !== $to->dimensions()) {
            throw new InvalidArgumentException('Copying needs values of the same dimensions on both sides, ['.$from->key().'] and ['.$to->key().'] given.');
        }

        $attributes ??= $this->getDimensionalAttributes();

        foreach ($attributes as $attribute) {
            $this->getModelDimensions()->dimensionsOf($attribute);
        }

        $stored = $this->getDimensionalValues();
        $changes = [];

        foreach ($stored as $key => $values) {
            $coordinate = Coordinate::fromKey($key);

            if (! self::coordinateHasValues($coordinate, $from)) {
                continue;
            }

            $target = $coordinate;

            foreach ($to->values() as $dimension => $value) {
                $target = $target->with($dimension, $value);
            }

            foreach ($values as $attribute => $value) {
                if (in_array($attribute, $attributes, true) && ($overwrite || ($stored[$target->key()][$attribute] ?? null) === null)) {
                    $changes[] = [$attribute, $target->key(), $value];
                }
            }
        }

        foreach ($changes as [$attribute, $key, $value]) {
            $this->changeDimensionalValue($attribute, $key, $value);
        }

        if ($relations) {
            foreach ($this->dimensionalPivotRelationNames($from) as $relation) {
                foreach ($this->dimensionalPivotRelation($relation)->storedCoordinateKeys() as $key) {
                    $coordinate = Coordinate::fromKey($key);

                    if (self::coordinateHasValues($coordinate, $from)) {
                        $target = $coordinate;

                        foreach ($to->values() as $dimension => $value) {
                            $target = $target->with($dimension, $value);
                        }

                        $this->queueDimensionalRelationWrite(['copy', $relation, $key, $target->key(), $overwrite]);
                    }
                }
            }
        }

        return $this;
    }

    /**
     * Forget everything stored exactly at a context, so reads there fall
     * back again: every value stored at a coordinate with all the given
     * values, and, when the model is saved, the dimensional pivot
     * relations' rows there. $wine->at(market: 'austria')->inheritAll()
     * does the same.
     *
     * @param  array<string, string>|Coordinate  $at
     */
    public function inheritDimensionalValues(array|Coordinate $at): static
    {
        $at = app(DimensionRegistry::class)->coordinate($at);

        if ($at->isEmpty()) {
            throw new InvalidArgumentException('Inheriting needs the values of at least one dimension.');
        }

        foreach ($this->getDimensionalValues() as $key => $values) {
            if (self::coordinateHasValues(Coordinate::fromKey($key), $at)) {
                foreach (array_keys($values) as $attribute) {
                    $this->changeDimensionalValue($attribute, $key, null);
                }
            }
        }

        foreach ($this->dimensionalPivotRelationNames($at) as $relation) {
            $this->queueDimensionalRelationWrite(['inherit', $relation, $at->values()]);
        }

        return $this;
    }

    /**
     * Whether the coordinate has every dimension of $values, with its value.
     */
    private static function coordinateHasValues(Coordinate $coordinate, Coordinate $values): bool
    {
        foreach ($values->values() as $dimension => $value) {
            if (! $coordinate->has($dimension) || $coordinate->get($dimension) !== $value) {
                return false;
            }
        }

        return true;
    }

    /**
     * The dimensional pivot relations that vary by every dimension of the
     * given values.
     *
     * @return list<string>
     */
    private function dimensionalPivotRelationNames(Coordinate $values): array
    {
        $names = [];

        foreach ($this->getModelDimensions()->relations() as $relation) {
            if (array_diff($values->dimensions(), $this->getModelDimensions()->relationDimensionsOf($relation)) !== []) {
                continue;
            }

            $built = method_exists($this, $relation) ? $this->{$relation}() : null;

            if ($built instanceof DimensionalBelongsToMany || $built instanceof DimensionalMorphToMany) {
                $names[] = $relation;
            }
        }

        return $names;
    }

    /*
     | Persistence
     |
     | Values are written inside Eloquent's own save lifecycle, so save(),
     | saveQuietly(), saveOrIgnore(), push() and a model's own save() all
     | write them:
     |
     | 1. "saving" and "creating"/"updating" listeners run; changes they make
     |    are part of this save;
     | 2. the storage prepares the row;
     | 3. the row is written, then the values;
     | 4. "created"/"updated" and "saved" listeners run with everything
     |    stored, and see dimensional attributes dirty and changed like
     |    columns. Values they change stay pending for the next save.
     |
     | Extensions
     |
     | Packages built on this one (Translations' states, say) take part in
     | the same lifecycle with hook methods on the model, called when the
     | model has them (a trait of the package adds them):
     |
     | - hasPendingDimensionalExtensionWrites(): bool: save() opens its
     |   transaction even when no value changed, and the lock refuses to
     |   start while true;
     | - dimensionalExtensionSnapshot(): mixed, taken before save() and the
     |   lock begin, and restoreDimensionalExtensions(mixed $snapshot),
     |   called with it when they fail: pending again what was pending;
     | - dimensionalValuesWrittenExtension(array $changes): once the values
     |   are written, before "created"/"updated" listeners run (coordinate
     |   key => attribute => value, null: forgotten);
     | - writeDimensionalExtensions(): in the save's transaction, once the
     |   model is saved and "saved" listeners ran;
     | - reloadDimensionalExtensionsForUpdate(): by the lock, once the
     |   values are reloaded, with the model's row locked;
     | - dimensionalExtensionRowRelations(): list<string>: relations whose
     |   rows are deleted with the model (not on soft delete), in the
     |   delete's transaction, and left out of replicas.
     |
     | lockDimensionalOwnerOrFail() and ensureDimensionalConnection() are
     | for extensions writing rows of their own.
     */

    /**
     * Writes the model and its values in one transaction. After a failure
     * every change is pending again, and a new model is still new, so
     * save() can be called again.
     */
    public function save(array $options = []): bool
    {
        if (
            $this->dimensionalChanges === []
            && ! $this->hasPendingDimensionalRelationWrites()
            && ! $this->hasPendingDimensionalExtensionWork()
            && ! $this->hasListenersBeforeDimensionalWrite()
        ) {
            return parent::save($options);
        }

        $extensions = $this->dimensionalExtensionHook('dimensionalExtensionSnapshot');
        $before = $this->dimensionalStorageSnapshot();
        $logged = count($this->dimensionalWriteLog);
        $relationWrites = count($this->dimensionalRelationWriteLog);
        $this->dimensionalSaveDepth++;

        try {
            return $this->getConnection()->transaction(function () use ($options): bool {
                $saved = parent::save($options);

                if ($saved) {
                    $this->dimensionalExtensionHook('writeDimensionalExtensions');
                }

                return $saved;
            });
        } catch (Throwable $exception) {
            $this->restoreAfterFailedDimensionalSave($before, $logged);
            $this->dimensionalExtensionHook('restoreDimensionalExtensions', $extensions);

            // Relation writes rolled back with the transaction: pending again.
            foreach (array_reverse(array_splice($this->dimensionalRelationWriteLog, $relationWrites)) as $writes) {
                $this->restorePendingDimensionalRelations($writes);
            }

            throw $exception;
        } finally {
            if (--$this->dimensionalSaveDepth === 0) {
                $this->dimensionalWriteLog = [];
                $this->dimensionalRelationWriteLog = [];
                $this->dimensionalOwnerLocked = false;
            }
        }
    }

    /**
     * Read, decide and write without lost updates. In one transaction:
     * locks the model's row, reads its values again with locking reads,
     * calls $callback with the model, then saves what the callback
     * changed. No other save of the model can change its values between
     * that read and the write.
     *
     * When the callback or the save fails, nothing is written and the
     * changes the callback made are discarded: they were decided from a
     * read whose lock is gone.
     *
     * Throws ModelNotFoundException when the model's row no longer exists.
     *
     * @template TReturn
     *
     * @param  Closure(static): TReturn  $callback
     * @return TReturn
     */
    public function lockDimensionalValuesForUpdate(Closure $callback): mixed
    {
        if (! $this->exists) {
            throw new LogicException('Dimensional values of a model that is not saved yet cannot be locked.');
        }

        if ($this->dimensionalChanges !== [] || $this->hasPendingDimensionalExtensionWork()) {
            throw new LogicException('Save or discard the unsaved dimensional values before locking them.');
        }

        $extensions = $this->dimensionalExtensionHook('dimensionalExtensionSnapshot');
        $surrounded = $this->getConnection()->transactionLevel() > 0;

        try {
            return $this->getConnection()->transaction(function () use ($callback, $surrounded): mixed {
                if (! $this->lockDimensionalOwnerForReading($surrounded)) {
                    throw (new ModelNotFoundException)->setModel(static::class, [$this->getKey()]);
                }

                $this->reloadDimensionalValuesForUpdate();
                $this->dimensionalExtensionHook('reloadDimensionalExtensionsForUpdate');

                $result = $callback($this);

                $this->save();

                return $result;
            });
        } catch (Throwable $exception) {
            $this->dimensionalChanges = [];
            $this->dimensionalExtensionHook('restoreDimensionalExtensions', $extensions);

            throw $exception;
        }
    }

    /**
     * Unsaved values make the model dirty, so Eloquent updates it
     * (timestamps, "updating"/"updated" events, touched owners) even when
     * only values changed. getDirty() stays column-level: it is what
     * Eloquent writes.
     */
    public function isDirty($attributes = null): bool
    {
        $attributes = is_array($attributes) ? $attributes : func_get_args();

        return parent::isDirty($attributes) || $this->hasChanges($this->dirtyDimensionalAttributes(), $attributes);
    }

    /**
     * Whether the last update changed the attributes, dimensional ones
     * included. Like for columns, inserts do not count.
     */
    public function wasChanged($attributes = null): bool
    {
        $attributes = is_array($attributes) ? $attributes : func_get_args();

        return parent::wasChanged($attributes) || $this->hasChanges($this->changedDimensionalAttributes, $attributes);
    }

    public function syncChanges(): static
    {
        parent::syncChanges();

        $this->changedDimensionalAttributes = [];

        foreach ($this->dimensionalWrite ?? [] as $values) {
            $this->changedDimensionalAttributes += array_fill_keys(array_keys($values), true);
        }

        return $this;
    }

    /**
     * Ends a save's dirty state, like it does for columns.
     */
    public function syncOriginal(): static
    {
        parent::syncOriginal();

        $this->dimensionalWrite = null;

        return $this;
    }

    public function discardChanges(): static
    {
        parent::discardChanges();

        $this->dimensionalChanges = [];
        $this->dimensionalWrite = null;
        $this->changedDimensionalAttributes = [];

        return $this;
    }

    /**
     * Reloading the model discards unsaved values, like it discards
     * unsaved attribute changes.
     */
    public function refresh(): static
    {
        if ($this->exists) {
            parent::refresh();

            $this->dimensionalChanges = [];

            if (self::usesVariants()) {
                ModelVariants::forget($this);
            }
        }

        return $this;
    }

    /**
     * Deletes the model with the rows that hold its values and its
     * variants, in one transaction. A soft delete keeps them.
     */
    public function delete()
    {
        if (! $this->exists || ($this->ownedDimensionalRowRelations() === [] && ! self::usesVariants())) {
            return parent::delete();
        }

        return $this->getConnection()->transaction(fn () => parent::delete());
    }

    /**
     * Hooks values into Eloquent's lifecycle. Runs with events disabled
     * too (saveQuietly(), deleteQuietly()):
     *
     * - a write is prepared once "creating"/"updating" listeners ran, and
     *   written before "created"/"updated" listeners run;
     * - value rows are deleted once "deleting" listeners allowed the
     *   delete, before the model's row.
     */
    protected function fireModelEvent($event, $halt = true)
    {
        // Relations filled with fillDimensionalRelations() and the like are
        // written once the model's row and values are, before "saved".
        if ($event === 'saved' && $this->hasPendingDimensionalRelationWrites()) {
            $this->dimensionalRelationWriteLog[] = $this->writePendingDimensionalRelations();
        }

        if ($event === 'created' || $event === 'updated') {
            $this->dimensionalOwnerInserted = $event === 'created';

            if ($event === 'created') {
                $this->markDimensionalOwnerLocked();
            }

            try {
                $this->storeDimensionalWrite();
            } finally {
                $this->dimensionalOwnerInserted = false;
            }
        }

        $result = parent::fireModelEvent($event, $halt);

        if (($event === 'creating' || $event === 'updating') && $result !== false) {
            $this->beginDimensionalWrite();
        }

        if ($event === 'deleting' && $result !== false) {
            $this->deleteDimensionalRows();
            $this->dimensionalModelDeleting();
        }

        return $result;
    }

    /**
     * Eloquent skips the update, its "updated" event and syncChanges()
     * when no column changed. A value-only change of a model without
     * timestamps is still an update.
     */
    protected function performUpdate(Builder $query)
    {
        if (! parent::performUpdate($query)) {
            return false;
        }

        if ($this->dimensionalWrite !== null && ! $this->dimensionalWriteStored) {
            $this->syncChanges();
            $this->fireModelEvent('updated', false);
        }

        return true;
    }

    /**
     * The replica carries the same values as unsaved changes. Attributes
     * in $except are left out, as for columns.
     */
    public function replicate(?array $except = null): static
    {
        // Dimensional columns (JSON storage) are not copied as columns: the
        // values are added below as changes, like in every storage.
        $replica = parent::replicate([...($except ?? []), ...$this->getDimensionalAttributes()]);

        // Eloquent copies loaded relations; these rows belong to this model.
        foreach ($this->ownedDimensionalRowRelations() as $relation) {
            $replica->unsetRelation($relation);
        }

        $excluded = array_flip($except ?? []);

        foreach ($this->getDimensionalValues() as $coordinate => $values) {
            foreach (array_diff_key($values, $excluded) as $attribute => $value) {
                $replica->changeDimensionalValue($attribute, $coordinate, $value);
            }
        }

        return $replica;
    }

    /*
     | Query scopes
     */

    /**
     * Eager load only the rows that reads need at the current coordinate,
     * or at each of the given values (the context filling the rest). A
     * model asked for anything else loads all of its rows, lazily.
     * with('dimensionalValues') loads all rows of every model.
     *
     * @param  Builder<static>  $query
     * @param  array<string, string>|Coordinate  ...$at
     */
    #[Scope]
    protected function withDimensionalValues(Builder $query, array|Coordinate ...$at): void
    {
        $this->eagerLoadDimensionalValues($query, $at === [] ? [[]] : array_values($at));
    }

    /**
     * Compare a dimensional value. By default the value a read shows
     * ($model->volume): the current coordinate (or the given values, the
     * context filling the rest), with fallback. With $fallback false, only
     * the value stored exactly at that coordinate. A null value with "="
     * or "!=" tests for a missing or present value.
     *
     * The candidates are computed when the scope is called, so a query
     * built within() some values keeps them.
     *
     * Operands are strings, finite numbers, backed enums or Stringable
     * objects. Values compare like the storage's columns.
     *
     * @param  Builder<static>  $query
     * @param  array<string, string>|Coordinate  $at
     * @param  bool|list<string>  $fallback
     */
    #[Scope]
    protected function whereDimensional(
        Builder $query,
        string $attribute,
        string $operator,
        mixed $value,
        array|Coordinate $at = [],
        bool|array $fallback = true,
    ): void {
        $this->addDimensionalWhere($query, $attribute, $operator, $value, $at, $fallback, 'and');
    }

    /**
     * @param  Builder<static>  $query
     * @param  array<string, string>|Coordinate  $at
     * @param  bool|list<string>  $fallback
     */
    #[Scope]
    protected function orWhereDimensional(
        Builder $query,
        string $attribute,
        string $operator,
        mixed $value,
        array|Coordinate $at = [],
        bool|array $fallback = true,
    ): void {
        $this->addDimensionalWhere($query, $attribute, $operator, $value, $at, $fallback, 'or');
    }

    /**
     * Models with a value stored exactly at the coordinate.
     *
     * @param  Builder<static>  $query
     * @param  array<string, string>|Coordinate  $at
     */
    #[Scope]
    protected function whereHasDimensionalValue(Builder $query, string $attribute, array|Coordinate $at = []): void
    {
        $this->addDimensionalWhere($query, $attribute, '!=', null, $at, false, 'and');
    }

    /**
     * Models without a value stored exactly at the coordinate.
     *
     * @param  Builder<static>  $query
     * @param  array<string, string>|Coordinate  $at
     */
    #[Scope]
    protected function whereDoesntHaveDimensionalValue(Builder $query, string $attribute, array|Coordinate $at = []): void
    {
        $this->addDimensionalWhere($query, $attribute, '=', null, $at, false, 'and');
    }

    /**
     * Order by a dimensional value, with fallback unless $fallback is
     * false. Missing values sort last in both directions, on every
     * database.
     *
     * @param  Builder<static>  $query
     * @param  array<string, string>|Coordinate  $at
     * @param  bool|list<string>  $fallback
     */
    #[Scope]
    protected function orderByDimensional(
        Builder $query,
        string $attribute,
        string $direction = 'asc',
        array|Coordinate $at = [],
        bool|array $fallback = true,
    ): void {
        $direction = strtolower($direction);

        if (! in_array($direction, ['asc', 'desc'], true)) {
            throw new InvalidArgumentException("Order direction must be \"asc\" or \"desc\", [{$direction}] given.");
        }

        if (($target = $this->dimensionalVariantTarget($attribute, $at, $fallback)) !== null) {
            $order = app(ModelVariants::class)->orderSql($this, $query, $attribute, $target, $direction);

            if ($order === null) {
                return;
            }

            [$sql, $bindings] = $order;
        } else {
            [$sql, $bindings] = $this->orderDimensionalSql($query, $this->dimensionalQueryValue($query, $attribute, $at, $fallback), $direction);
        }

        $query->orderByRaw($sql, $bindings);
    }

    /**
     * Dimensional values keyed by $key (the primary key by default), read
     * in one query without hydrating models, with fallback unless
     * $fallback is false. Values are typed like model reads.
     *
     * @param  Builder<static>  $query
     * @param  array<string, string>|Coordinate  $at
     * @param  bool|list<string>  $fallback
     * @return Collection<array-key, mixed>
     */
    #[Scope]
    protected function pluckDimensional(
        Builder $query,
        string $attribute,
        ?string $key = null,
        array|Coordinate $at = [],
        bool|array $fallback = true,
    ): Collection {
        return $this->pluckDimensionalValues(
            clone $query,
            $attribute,
            $this->dimensionalQueryCandidates($attribute, $at, $fallback),
            $this->qualifyColumn($key ?? $this->getKeyName()),
        );
    }

    /**
     * Models whose value is one of the operands, with fallback unless
     * $fallback is false. A missing value matches neither whereDimensionalIn()
     * nor whereDimensionalNotIn(). Like whereIn(), an empty list matches
     * nothing (whereDimensionalNotIn(): everything).
     *
     * @param  Builder<static>  $query
     * @param  iterable<mixed>  $values
     * @param  array<string, string>|Coordinate  $at
     * @param  bool|list<string>  $fallback
     */
    #[Scope]
    protected function whereDimensionalIn(Builder $query, string $attribute, iterable $values, array|Coordinate $at = [], bool|array $fallback = true): void
    {
        $this->addDimensionalWhereIn($query, $attribute, $values, $at, $fallback, 'and', false);
    }

    /**
     * @param  Builder<static>  $query
     * @param  iterable<mixed>  $values
     * @param  array<string, string>|Coordinate  $at
     * @param  bool|list<string>  $fallback
     */
    #[Scope]
    protected function orWhereDimensionalIn(Builder $query, string $attribute, iterable $values, array|Coordinate $at = [], bool|array $fallback = true): void
    {
        $this->addDimensionalWhereIn($query, $attribute, $values, $at, $fallback, 'or', false);
    }

    /**
     * @param  Builder<static>  $query
     * @param  iterable<mixed>  $values
     * @param  array<string, string>|Coordinate  $at
     * @param  bool|list<string>  $fallback
     */
    #[Scope]
    protected function whereDimensionalNotIn(Builder $query, string $attribute, iterable $values, array|Coordinate $at = [], bool|array $fallback = true): void
    {
        $this->addDimensionalWhereIn($query, $attribute, $values, $at, $fallback, 'and', true);
    }

    /**
     * @param  Builder<static>  $query
     * @param  iterable<mixed>  $values
     * @param  array<string, string>|Coordinate  $at
     * @param  bool|list<string>  $fallback
     */
    #[Scope]
    protected function orWhereDimensionalNotIn(Builder $query, string $attribute, iterable $values, array|Coordinate $at = [], bool|array $fallback = true): void
    {
        $this->addDimensionalWhereIn($query, $attribute, $values, $at, $fallback, 'or', true);
    }

    /**
     * Add the attribute's value as the column $as, with fallback unless
     * $fallback is false, typed like model reads once the models are
     * fetched (get(), first(), paginate()). $as must not be a dimensional
     * attribute: $model->{attribute} reads the storage, not the column.
     * Without a select yet, the model's columns are selected first.
     *
     * @param  Builder<static>  $query
     * @param  array<string, string>|Coordinate  $at
     * @param  bool|list<string>  $fallback
     */
    #[Scope]
    protected function selectDimensional(Builder $query, string $attribute, string $as, array|Coordinate $at = [], bool|array $fallback = true): void
    {
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $as) !== 1) {
            throw new InvalidArgumentException("[{$as}] is not a valid column alias.");
        }

        if ($this->isDimensionalAttribute($as)) {
            throw new InvalidArgumentException("Select [{$attribute}] as another name than [{$as}]: [{$as}] is a dimensional attribute, read from its storage.");
        }

        $candidates = $this->dimensionalQueryCandidates($attribute, $at, $fallback);

        if ($query->getQuery()->columns === null) {
            $query->select($query->qualifyColumn('*'));
        }

        $this->selectDimensionalValue($query, $attribute, $candidates, $as);
    }

    /**
     * Give each fetched model the typed value of the column $as, as if it
     * had been read, without making the model dirty.
     *
     * @param  Builder<static>  $query
     * @param  Closure(mixed): mixed  $cast  Raw selected value => typed value.
     *
     * @internal
     */
    protected static function castSelectedDimensionalValue(Builder $query, string $as, Closure $cast): void
    {
        $query->afterQuery(static function (mixed $result) use ($as, $cast): void {
            if (! is_iterable($result)) {
                return;
            }

            foreach ($result as $model) {
                if ($model instanceof Model && array_key_exists($as, $attributes = $model->getAttributes())) {
                    $model->setRawAttributes([...$attributes, $as => $cast($attributes[$as])], true);
                }
            }
        });
    }

    /*
     | Internals
     */

    /**
     * The value at the coordinate, including unsaved changes. Null when
     * missing.
     */
    private function dimensionalValue(string $attribute, string $coordinate): mixed
    {
        if (isset($this->dimensionalChanges[$coordinate]) && array_key_exists($attribute, $this->dimensionalChanges[$coordinate])) {
            return $this->dimensionalChanges[$coordinate][$attribute];
        }

        return $this->storedDimensionalValue($attribute, $coordinate);
    }

    /**
     * The value a read at the coordinate shows, with fallback. A saved
     * HasVariants model without unsaved changes of the attribute reads it
     * at the coordinate its variant names, without trying candidates.
     */
    private function readDimensionalValue(string $attribute, Coordinate $coordinate): mixed
    {
        if (self::usesVariants() && $this->exists && ! $this->hasUnsavedDimensionalValue($attribute)) {
            [$served, $source] = app(ModelVariants::class)->source($this, $attribute, $coordinate);

            if ($served) {
                return $source === null ? null : $this->dimensionalValue($attribute, $source);
            }
        }

        return $this->findDimensionalValue($attribute, $coordinate, true)[1];
    }

    private function hasUnsavedDimensionalValue(string $attribute): bool
    {
        foreach ($this->dimensionalChanges as $changes) {
            if (array_key_exists($attribute, $changes)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  bool|list<string>  $fallback
     * @return array{0: Coordinate|null, 1: mixed} [source coordinate, value]
     */
    private function findDimensionalValue(string $attribute, Coordinate $coordinate, bool|array $fallback): array
    {
        $candidates = $fallback === false
            ? [$coordinate]
            : $this->getModelDimensions()->candidates($attribute, $coordinate, $fallback === true ? null : $fallback);

        foreach ($candidates as $candidate) {
            $value = $this->dimensionalValue($attribute, $candidate->key());

            if ($value !== null) {
                return [$candidate, $value];
            }
        }

        return [null, null];
    }

    private function changeDimensionalValue(string $attribute, string $coordinate, mixed $value): static
    {
        if ($value === $this->storedDimensionalValue($attribute, $coordinate)) {
            unset($this->dimensionalChanges[$coordinate][$attribute]);

            if (($this->dimensionalChanges[$coordinate] ?? null) === []) {
                unset($this->dimensionalChanges[$coordinate]);
            }

            return $this;
        }

        $this->dimensionalChanges[$coordinate][$attribute] = $value;

        return $this;
    }

    private function beginDimensionalWrite(): void
    {
        $this->lastDimensionalChanges = [];
        $this->dimensionalWriteBefore = [];

        if ($this->dimensionalChanges === []) {
            $this->dimensionalWrite = null;

            return;
        }

        $this->dimensionalWrite = $this->dimensionalChanges;
        $this->dimensionalWriteStored = false;

        foreach ($this->dimensionalWrite as $coordinate => $values) {
            foreach (array_keys($values) as $attribute) {
                $this->dimensionalWriteBefore[$coordinate][$attribute] = $this->storedDimensionalValue($attribute, $coordinate);
            }
        }

        $this->prepareDimensionalWrite($this->dimensionalWrite);
    }

    private function storeDimensionalWrite(): void
    {
        if ($this->dimensionalWrite === null || $this->dimensionalWriteStored) {
            return;
        }

        $changes = $this->dimensionalWrite;
        $this->dimensionalWriteStored = true;

        $this->writeDimensionalValues($changes);
        $this->dimensionalValuesWritten($changes);
        $this->dimensionalExtensionHook('dimensionalValuesWrittenExtension', $changes);

        foreach ($changes as $coordinate => $values) {
            foreach ($values as $attribute => $value) {
                $this->lastDimensionalChanges[$coordinate][$attribute] = [$this->dimensionalWriteBefore[$coordinate][$attribute] ?? null, $value];
            }
        }

        // No listener ran since beginDimensionalWrite(), so every change
        // written is still pending with the same value.
        foreach ($changes as $coordinate => $values) {
            $this->dimensionalChanges[$coordinate] = array_diff_key($this->dimensionalChanges[$coordinate] ?? [], $values);

            if ($this->dimensionalChanges[$coordinate] === []) {
                unset($this->dimensionalChanges[$coordinate]);
            }
        }

        if ($this->dimensionalSaveDepth > 0) {
            $this->dimensionalWriteLog[] = $changes;
        }
    }

    /**
     * Called in the save's transaction once the changes are written, the
     * model's own row included: variants are materialized.
     *
     * @param  array<string, array<string, mixed>>  $changes  Coordinate key => attribute => value (null: forgotten).
     */
    private function dimensionalValuesWritten(array $changes): void
    {
        if (self::usesVariants()) {
            app(ModelVariants::class)->materialize($this, $changes);
        }
    }

    /**
     * Called once "deleting" listeners allowed a delete, after the value
     * rows are deleted: a model deleted for good loses its variants.
     */
    private function dimensionalModelDeleting(): void
    {
        if (self::usesVariants() && (! method_exists($this, 'isForceDeleting') || $this->isForceDeleting())) {
            app(ModelVariants::class)->delete($this);
        }
    }

    /**
     * Call an extension hook (see Persistence) when the model has it.
     */
    private function dimensionalExtensionHook(string $hook, mixed ...$arguments): mixed
    {
        return method_exists($this, $hook) ? $this->{$hook}(...$arguments) : null;
    }

    private function hasPendingDimensionalExtensionWork(): bool
    {
        return $this->dimensionalExtensionHook('hasPendingDimensionalExtensionWrites') === true;
    }

    /**
     * The relations whose rows are deleted with the model: the storage's
     * and the extensions'.
     *
     * @return list<string>
     */
    private function ownedDimensionalRowRelations(): array
    {
        $extensions = $this->dimensionalExtensionHook('dimensionalExtensionRowRelations');

        return [...$this->dimensionalRowRelations(), ...(is_array($extensions) ? array_values(array_filter($extensions, is_string(...))) : [])];
    }

    /**
     * Whether the class uses HasVariants.
     */
    private static function usesVariants(): bool
    {
        static $uses = [];

        return $uses[static::class] ??= isset(class_uses_recursive(static::class)[HasVariants::class]);
    }

    /**
     * Rows go before the model's row, so foreign keys without cascade do
     * not block the delete. The owner lock makes writers that are still
     * adding rows finish first, so their rows are deleted too.
     */
    private function deleteDimensionalRows(): void
    {
        if (method_exists($this, 'isForceDeleting') && ! $this->isForceDeleting()) {
            return;
        }

        $relations = $this->ownedDimensionalRowRelations();

        if ($relations === []) {
            return;
        }

        $this->lockDimensionalOwner();

        foreach ($relations as $relation) {
            $this->{$relation}()->delete();
            $this->unsetRelation($relation);
        }
    }

    /**
     * Lock the model's row until the transaction ends. Writers lock it
     * before adding value rows and delete() locks it before deleting them,
     * so a row is never added for a model being deleted. Returns false
     * when the row does not exist (any more).
     */
    private function lockDimensionalOwner(): bool
    {
        $this->lockSqliteForDimensionalWriting();

        return $this->newQueryWithoutScopes()
            ->whereKey($this->getKeyForSaveQuery())
            ->toBase()
            ->lockForUpdate()
            ->first([$this->getKeyName()]) !== null;
    }

    /**
     * lockDimensionalOwner() for lockDimensionalValuesForUpdate(): on
     * SQLite, a surrounding transaction whose snapshot is stale cannot
     * take the write lock, and is refused before anything is read.
     */
    private function lockDimensionalOwnerForReading(bool $surrounded): bool
    {
        try {
            return $this->lockDimensionalOwner();
        } catch (QueryException $exception) {
            if ($surrounded && $this->getConnection()->getDriverName() === 'sqlite' && in_array($exception->errorInfo[1] ?? null, [5, 6], true)) {
                throw new DimensionalLockException(static::class, $this->getKey(), $exception);
            }

            throw $exception;
        }
    }

    /**
     * SQLite has no row locks, and its transactions begin as readers
     * (DEFERRED, Laravel's default): a read inside one may see a snapshot
     * that another connection has changed since. A write that matches no
     * row takes the database's write lock first, so what is read next is
     * current. Other databases lock rows.
     */
    private function lockSqliteForDimensionalWriting(): void
    {
        if ($this->getConnection()->getDriverName() !== 'sqlite') {
            return;
        }

        $key = $this->getKeyName();

        $this->newQueryWithoutScopes()->toBase()->whereRaw('0 = 1')->update([$key => $this->getConnection()->raw($this->getConnection()->getQueryGrammar()->wrap($key))]);
    }

    /**
     * Before value rows are added: lock the model's row, or fail when it
     * was deleted meanwhile, as a foreign key would. Extensions call it
     * before writing rows of their own.
     */
    protected function lockDimensionalOwnerOrFail(): void
    {
        // An insert locks the new row; an update may have matched no row.
        if ($this->dimensionalOwnerInserted || $this->dimensionalOwnerLocked) {
            return;
        }

        if (! $this->lockDimensionalOwner()) {
            throw (new ModelNotFoundException)->setModel(static::class, [$this->getKey()]);
        }

        $this->markDimensionalOwnerLocked();
    }

    /**
     * Record that the model's row is locked, for the rest of the save in
     * progress. Outside save() nothing is recorded: each write locks.
     */
    private function markDimensionalOwnerLocked(): void
    {
        $this->dimensionalOwnerLocked = $this->dimensionalSaveDepth > 0;
    }

    /**
     * Rows on another connection would not be part of the model's
     * transaction or lock. Extensions call it for rows of their own.
     */
    protected function ensureDimensionalConnection(Model $related): void
    {
        $connection = $this->getConnection()->getName();
        $relatedConnection = $related->getConnection()->getName();

        if ($connection !== $relatedConnection) {
            throw InvalidDimensionalModelException::connectionMismatch(static::class, $related::class, (string) $connection, (string) $relatedConnection);
        }
    }

    private function hasListenersBeforeDimensionalWrite(): bool
    {
        $dispatcher = static::getEventDispatcher();

        if ($dispatcher === null) {
            return false;
        }

        foreach (['saving', 'creating', 'updating'] as $event) {
            if ($dispatcher->hasListeners("eloquent.{$event}: ".static::class)) {
                return true;
            }
        }

        return false;
    }

    /**
     * What a failed save restores: whether the model existed, its key, the
     * dimensional columns (JSON storage) and the loaded value rows.
     *
     * @return array{exists: bool, key: array<string, mixed>, attributes: array<string, mixed>, original: array<string, mixed>, relations: array<string, mixed>}
     */
    private function dimensionalStorageSnapshot(): array
    {
        $relations = [];

        foreach ($this->dimensionalRowRelations() as $relation) {
            $relations[$relation] = $this->relations[$relation] ?? null;
        }

        $dimensional = DeclarationReader::of(static::class)->attributes;

        return [
            'exists' => $this->exists,
            'key' => array_intersect_key($this->attributes, [$this->getKeyName() => true]),
            'attributes' => array_intersect_key($this->attributes, $dimensional),
            'original' => array_intersect_key($this->original, $dimensional),
            'relations' => $relations,
        ];
    }

    /**
     * @param  array{exists: bool, key: array<string, mixed>, attributes: array<string, mixed>, original: array<string, mixed>, relations: array<string, mixed>}  $before
     */
    private function restoreAfterFailedDimensionalSave(array $before, int $logged): void
    {
        // A failed save wrote nothing.
        $this->lastDimensionalChanges = [];

        $dimensional = DeclarationReader::of(static::class)->attributes;

        $this->attributes = array_replace(array_diff_key($this->attributes, $dimensional), $before['attributes']);
        $this->original = array_replace(array_diff_key($this->original, $dimensional), $before['original']);

        // The insert was rolled back: the model is new again.
        if (! $before['exists'] && $this->exists) {
            $this->exists = false;
            $this->wasRecentlyCreated = false;
            $this->attributes = array_replace(array_diff_key($this->attributes, [$this->getKeyName() => true]), $before['key']);
        }

        // Writes replace the loaded collections, so the old ones are intact.
        foreach ($before['relations'] as $relation => $rows) {
            if ($rows !== null) {
                $this->setRelation($relation, $rows);
            } else {
                $this->unsetRelation($relation);
            }
        }

        // Changes made since take precedence over the ones rolled back.
        foreach (array_splice($this->dimensionalWriteLog, $logged) as $changes) {
            $this->dimensionalChanges = self::mergeDimensionalChanges($changes, $this->dimensionalChanges);
        }

        $this->dimensionalWrite = null;
    }

    /**
     * @param  array<string, array<string, mixed>>  $base
     * @param  array<string, array<string, mixed>>  $changes
     * @return array<string, array<string, mixed>>
     */
    private static function mergeDimensionalChanges(array $base, array $changes): array
    {
        foreach ($changes as $coordinate => $values) {
            $base[$coordinate] = array_replace($base[$coordinate] ?? [], $values);
        }

        return $base;
    }

    /**
     * Coordinates sorted by key, attributes in declaration order.
     *
     * @param  array<string, array<string, mixed>>  $values
     * @return array<string, array<string, mixed>>
     */
    private static function sortDimensionalValues(array $values): array
    {
        ksort($values, SORT_STRING);

        $order = DeclarationReader::of(static::class)->attributes;

        foreach ($values as $coordinate => $attributes) {
            $values[$coordinate] = array_intersect_key(array_replace($order, $attributes), $attributes);
        }

        return $values;
    }

    /**
     * The coordinate keys a query tries, in order: the attribute's
     * coordinate at the given values, and its fallbacks when asked.
     *
     * @param  array<string, string>|Coordinate  $at
     * @param  bool|list<string>  $fallback
     * @return non-empty-list<string>
     */
    private function dimensionalQueryCandidates(string $attribute, array|Coordinate $at, bool|array $fallback): array
    {
        $dimensions = $this->getModelDimensions();
        $coordinate = $dimensions->coordinate($attribute, $at);
        $fallback = $dimensions->fallbackOf($attribute, $fallback);

        if ($fallback === false) {
            return [$coordinate->key()];
        }

        return array_map(
            static fn (Coordinate $candidate): string => $candidate->key(),
            $dimensions->candidates($attribute, $coordinate, $fallback === true ? null : $fallback),
        );
    }

    /**
     * @param  Builder<static>  $query
     * @param  array<string, string>|Coordinate  $at
     * @param  bool|list<string>  $fallback
     * @return array{0: string, 1: list<mixed>}
     */
    private function dimensionalQueryValue(Builder $query, string $attribute, array|Coordinate $at, bool|array $fallback): array
    {
        return $this->dimensionalValueSql($query, $attribute, $this->dimensionalQueryCandidates($attribute, $at, $fallback));
    }

    /**
     * A HasVariants model's copied variant column, when a query with
     * fallback at a served context can compare it instead.
     *
     * @param  array<string, string>|Coordinate  $at
     * @param  bool|list<string>  $fallback
     * @return array{0: mixed, 1: string, 2: array<string, int>|null}|null
     */
    private function dimensionalVariantTarget(string $attribute, array|Coordinate $at, bool|array $fallback): ?array
    {
        // Variants hold full-fallback results only.
        return self::usesVariants() && $this->getModelDimensions()->fallbackOf($attribute, $fallback) === true
            ? app(ModelVariants::class)->queryTarget($this, $attribute, $at)
            : null;
    }

    /**
     * @param  Builder<static>  $query
     * @param  array<string, string>|Coordinate  $at
     * @param  bool|list<string>  $fallback
     */
    private function addDimensionalWhere(
        Builder $query,
        string $attribute,
        string $operator,
        mixed $value,
        array|Coordinate $at,
        bool|array $fallback,
        string $boolean,
    ): void {
        $operator = strtolower(trim($operator));

        if (! in_array($operator, ['=', '!=', '<>', '<', '>', '<=', '>=', 'like', 'not like', 'ilike', 'not ilike'], true)) {
            throw new InvalidArgumentException("Unsupported dimensional query operator [{$operator}].");
        }

        if (str_contains($operator, 'ilike') && $query->getModel()->getConnection()->getDriverName() !== 'pgsql') {
            throw new InvalidArgumentException("Operator [{$operator}] is only supported on PostgreSQL.");
        }

        if (($target = $this->dimensionalVariantTarget($attribute, $at, $fallback)) !== null) {
            [$condition, $bindings] = $value === null
                ? app(ModelVariants::class)->conditionSql($this, $query, $attribute, $target, '{column} is not null', [], match ($operator) {
                    '=' => true,
                    '!=', '<>' => false,
                    default => throw new InvalidArgumentException("Operator [{$operator}] cannot be compared with null."),
                })
                : app(ModelVariants::class)->conditionSql($this, $query, $attribute, $target, "{column} {$operator} ?", [self::dimensionalOperand($operator, $value)]);

            $query->whereRaw($condition, $bindings, $boolean);

            return;
        }

        $sql = $this->dimensionalQueryValue($query, $attribute, $at, $fallback);

        if ($value === null) {
            $null = match ($operator) {
                '=' => 'is null',
                '!=', '<>' => 'is not null',
                default => throw new InvalidArgumentException("Operator [{$operator}] cannot be compared with null."),
            };

            $query->whereRaw("{$sql[0]} {$null}", $sql[1], $boolean);

            return;
        }

        [$condition, $bindings] = $this->compareDimensionalSql($query, $sql, $operator, self::dimensionalOperand($operator, $value));

        $query->whereRaw($condition, $bindings, $boolean);
    }

    /**
     * @param  Builder<static>  $query
     * @param  iterable<mixed>  $values
     * @param  array<string, string>|Coordinate  $at
     * @param  bool|list<string>  $fallback
     */
    private function addDimensionalWhereIn(
        Builder $query,
        string $attribute,
        iterable $values,
        array|Coordinate $at,
        bool|array $fallback,
        string $boolean,
        bool $not,
    ): void {
        $operands = [];

        foreach ($values as $value) {
            $operands[] = self::dimensionalOperand('=', $value);
        }

        // Checked even when the list is empty.
        $target = $this->dimensionalVariantTarget($attribute, $at, $fallback);
        $sql = $target === null ? $this->dimensionalQueryValue($query, $attribute, $at, $fallback) : null;

        if ($operands === []) {
            $query->whereRaw($not ? '1 = 1' : '0 = 1', [], $boolean);

            return;
        }

        $operands = array_values(array_unique($operands, SORT_REGULAR));
        [$condition, $bindings] = $sql === null
            ? app(ModelVariants::class)->conditionSql($this, $query, $attribute, $target, '{column} '.($not ? 'not in' : 'in').' ('.implode(', ', array_fill(0, count($operands), '?')).')', $operands)
            : $this->compareDimensionalInSql($query, $sql, $operands, $not);

        $query->whereRaw($condition, $bindings, $boolean);
    }

    /**
     * Values compare with strings and numbers. Backed enums compare by
     * value, Stringable objects as strings.
     */
    private static function dimensionalOperand(string $operator, mixed $value): string|int|float
    {
        if ($value instanceof BackedEnum) {
            $value = $value->value;
        } elseif ($value instanceof Stringable) {
            $value = (string) $value;
        }

        if (! is_string($value) && ! is_int($value) && ! (is_float($value) && is_finite($value))) {
            throw new InvalidArgumentException('Dimensional values can be compared with strings and finite numbers, ['.get_debug_type($value).'] given.');
        }

        if (str_contains($operator, 'like') && ! is_string($value)) {
            throw new InvalidArgumentException("Operator [{$operator}] needs a string, [".get_debug_type($value).'] given.');
        }

        return $value;
    }

    /**
     * @return array<string, true>
     */
    private function dirtyDimensionalAttributes(): array
    {
        $attributes = [];

        foreach ([$this->dimensionalChanges, $this->dimensionalWrite ?? []] as $changes) {
            foreach ($changes as $values) {
                $attributes += array_fill_keys(array_keys($values), true);
            }
        }

        return $attributes;
    }
}
