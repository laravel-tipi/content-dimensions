<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Concerns;

use Closure;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use InvalidArgumentException;
use LogicException;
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
use Tipi\ContentDimensions\ResolvedValue;
use Tipi\ContentDimensions\Support\DeclarationReader;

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
            return $this->findDimensionalValue($key, $this->getModelDimensions()->coordinate($key), true)[1];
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
            $attributes[$attribute] = $this->getAttribute($attribute);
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

    public function getDimensionalValue(string $attribute, array|Coordinate $at = [], bool $fallback = false): mixed
    {
        return $this->findDimensionalValue($attribute, $this->getModelDimensions()->coordinate($attribute, $at), $fallback)[1];
    }

    public function getDimensionalValueOrFail(string $attribute, array|Coordinate $at = [], bool $fallback = false): mixed
    {
        $coordinate = $this->getModelDimensions()->coordinate($attribute, $at);

        [$source, $value] = $this->findDimensionalValue($attribute, $coordinate, $fallback);

        if ($source === null) {
            throw new MissingDimensionalValueException(static::class, $this->getKey(), $attribute, $coordinate->key(), $fallback);
        }

        return $value;
    }

    public function resolveDimensionalValue(string $attribute, array|Coordinate $at = []): ResolvedValue
    {
        $coordinate = $this->getModelDimensions()->coordinate($attribute, $at);

        [$source, $value] = $this->findDimensionalValue($attribute, $coordinate, true);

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
     */

    /**
     * Writes the model and its values in one transaction. After a failure
     * every change is pending again, and a new model is still new, so
     * save() can be called again.
     */
    public function save(array $options = []): bool
    {
        if ($this->dimensionalChanges === [] && ! $this->hasListenersBeforeDimensionalWrite()) {
            return parent::save($options);
        }

        $before = $this->dimensionalStorageSnapshot();
        $logged = count($this->dimensionalWriteLog);
        $this->dimensionalSaveDepth++;

        try {
            return $this->getConnection()->transaction(fn (): bool => parent::save($options));
        } catch (Throwable $exception) {
            $this->restoreAfterFailedDimensionalSave($before, $logged);

            throw $exception;
        } finally {
            if (--$this->dimensionalSaveDepth === 0) {
                $this->dimensionalWriteLog = [];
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

        if ($this->dimensionalChanges !== []) {
            throw new LogicException('Save or discard the unsaved dimensional values before locking them.');
        }

        $surrounded = $this->getConnection()->transactionLevel() > 0;

        try {
            return $this->getConnection()->transaction(function () use ($callback, $surrounded): mixed {
                if (! $this->lockDimensionalOwnerForReading($surrounded)) {
                    throw (new ModelNotFoundException)->setModel(static::class, [$this->getKey()]);
                }

                $this->reloadDimensionalValuesForUpdate();

                $result = $callback($this);

                $this->save();

                return $result;
            });
        } catch (Throwable $exception) {
            $this->dimensionalChanges = [];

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
        }

        return $this;
    }

    /**
     * Deletes the model and the rows that hold its values in one
     * transaction. A soft delete keeps them.
     */
    public function delete()
    {
        if (! $this->exists || $this->dimensionalRowRelations() === []) {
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
        $replica = parent::replicate($except);

        // Eloquent copies loaded relations; these rows belong to this model.
        foreach ($this->dimensionalRowRelations() as $relation) {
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
     * @return array{0: Coordinate|null, 1: mixed} [source coordinate, value]
     */
    private function findDimensionalValue(string $attribute, Coordinate $coordinate, bool $fallback): array
    {
        $candidates = $fallback ? $this->getModelDimensions()->candidates($attribute, $coordinate) : [$coordinate];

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
        if ($this->dimensionalChanges === []) {
            $this->dimensionalWrite = null;

            return;
        }

        $this->dimensionalWrite = $this->dimensionalChanges;
        $this->dimensionalWriteStored = false;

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
     * Rows go before the model's row, so foreign keys without cascade do
     * not block the delete. The owner lock makes writers that are still
     * adding rows finish first, so their rows are deleted too.
     */
    private function deleteDimensionalRows(): void
    {
        if (method_exists($this, 'isForceDeleting') && ! $this->isForceDeleting()) {
            return;
        }

        $relations = $this->dimensionalRowRelations();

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
     * was deleted meanwhile, as a foreign key would.
     *
     * @internal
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
     * transaction or lock.
     *
     * @internal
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
     * What a failed save restores: whether the model existed, its key and
     * the loaded value rows.
     *
     * @return array{exists: bool, key: array<string, mixed>, relations: array<string, mixed>}
     */
    private function dimensionalStorageSnapshot(): array
    {
        $relations = [];

        foreach ($this->dimensionalRowRelations() as $relation) {
            $relations[$relation] = $this->relations[$relation] ?? null;
        }

        return [
            'exists' => $this->exists,
            'key' => array_intersect_key($this->attributes, [$this->getKeyName() => true]),
            'relations' => $relations,
        ];
    }

    /**
     * @param  array{exists: bool, key: array<string, mixed>, relations: array<string, mixed>}  $before
     */
    private function restoreAfterFailedDimensionalSave(array $before, int $logged): void
    {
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
