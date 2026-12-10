<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Concerns;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MissingAttributeException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Collection;
use JsonException;
use Tipi\ContentDimensions\Exceptions\MalformedDimensionalValuesException;
use Tipi\ContentDimensions\Support\JsonValueSql;

/**
 * Stores each dimensional attribute in a JSON column on the model's own
 * table, as an object keyed by coordinate:
 * {"market:default": 750, "market:europe": 700}.
 *
 * - Reading never queries the database; withDimensionalValues() does
 *   nothing.
 * - Missing values are never stored: setting null removes the coordinate,
 *   and a column without values is stored as NULL.
 * - Values keep their JSON type. Queries compare by it: numbers as
 *   numbers, other values as text in the connection's collation.
 * - Saving merges the changed coordinates into a freshly locked copy of
 *   the columns, so concurrent edits at different coordinates are not lost.
 * - Saving values of a model deleted meanwhile fails with
 *   ModelNotFoundException, like the other storages.
 *
 * Do not add casts for the dimensional columns.
 *
 * @mixin Model
 */
trait HasJsonDimensions
{
    use HasDimensions;

    /**
     * attribute => [raw column value, decoded values by coordinate]
     *
     * @var array<string, array{0: mixed, 1: array<string, mixed>}>
     */
    private array $decodedDimensionalValues = [];

    protected function storedDimensionalValue(string $attribute, string $coordinate): mixed
    {
        return $this->decodedDimensionalColumn($attribute)[$coordinate] ?? null;
    }

    protected function storedDimensionalValues(): array
    {
        $values = [];

        foreach ($this->getDimensionalAttributes() as $attribute) {
            foreach ($this->decodedDimensionalColumn($attribute) as $coordinate => $value) {
                if ($value !== null) {
                    $values[$coordinate][$attribute] = $value;
                }
            }
        }

        return $values;
    }

    protected function dimensionalValueIsLoaded(string $attribute): bool
    {
        return ! $this->exists || array_key_exists($attribute, $this->attributes);
    }

    protected function prepareDimensionalWrite(array $changes): void
    {
        $attributes = [];

        foreach ($changes as $values) {
            foreach (array_keys($values) as $attribute) {
                $attributes[$attribute] = true;
            }
        }

        $attributes = array_keys($attributes);

        // Lock the row and start from the stored columns, so coordinates
        // other processes changed since this model was loaded are kept.
        if ($this->exists) {
            $this->lockSqliteForDimensionalWriting();
        }

        $stored = $this->exists
            ? $this->newQueryWithoutScopes()->whereKey($this->getKeyForSaveQuery())->toBase()->lockForUpdate()->first($attributes)
            : null;

        // Deleted meanwhile: fail like the other storages, instead of
        // reporting values as saved.
        if ($this->exists && $stored === null) {
            throw (new ModelNotFoundException)->setModel(static::class, [$this->getKey()]);
        }

        if ($stored !== null) {
            $this->markDimensionalOwnerLocked();
        }

        foreach ($attributes as $attribute) {
            $values = $stored !== null
                ? $this->decodeDimensionalColumn($attribute, $stored->{$attribute})
                : $this->decodedDimensionalColumn($attribute);

            foreach ($changes as $coordinate => $changed) {
                if (! array_key_exists($attribute, $changed)) {
                    continue;
                }

                if ($changed[$attribute] === null) {
                    unset($values[$coordinate]);
                } else {
                    $values[$coordinate] = $changed[$attribute];
                }
            }

            $this->attributes[$attribute] = self::encodeDimensionalColumn($values);
        }
    }

    protected function writeDimensionalValues(array $changes): void
    {
        // Written with the model row.
    }

    protected function reloadDimensionalValuesForUpdate(): void
    {
        $attributes = $this->getDimensionalAttributes();

        $stored = $this->newQueryWithoutScopes()->whereKey($this->getKeyForSaveQuery())->toBase()->lockForUpdate()->first($attributes);

        if ($stored === null) {
            throw (new ModelNotFoundException)->setModel(static::class, [$this->getKey()]);
        }

        foreach ($attributes as $attribute) {
            $this->attributes[$attribute] = $stored->{$attribute};
            $this->original[$attribute] = $stored->{$attribute};
        }
    }

    protected function eagerLoadDimensionalValues(Builder $query, array $at): void
    {
        // Values are columns of the model: nothing to load.
    }

    protected function dimensionalRowRelations(): array
    {
        return [];
    }

    /**
     * The members of the column at the candidates, the first one present.
     */
    protected function dimensionalValueSql(Builder $query, string $attribute, array $candidates): array
    {
        $sql = new JsonValueSql($query->getModel()->getConnection());
        $column = $query->getQuery()->getGrammar()->wrap($this->qualifyColumn($attribute));

        return [$sql->first(array_map(static fn (string $candidate): string => $sql->member($column, $candidate), $candidates)), []];
    }

    protected function dimensionalKeySql(Builder $query, array $value, bool $integer): array
    {
        return [(new JsonValueSql($query->getModel()->getConnection()))->key($value[0], $integer), $value[1]];
    }

    /**
     * Values compare by their JSON type: numbers numerically when the
     * operand is numeric, everything else as text.
     */
    protected function compareDimensionalSql(Builder $query, array $value, string $operator, string|int|float $operand): array
    {
        return (new JsonValueSql($query->getModel()->getConnection()))->compare($value, $operator, $operand);
    }

    protected function compareDimensionalInSql(Builder $query, array $value, array $operands, bool $not): array
    {
        return (new JsonValueSql($query->getModel()->getConnection()))->compareIn($value, $operands, $not);
    }

    /**
     * Numbers sort numerically before text, which sorts in the
     * connection's collation.
     */
    protected function orderDimensionalSql(Builder $query, array $value, string $direction): array
    {
        return (new JsonValueSql($query->getModel()->getConnection()))->order($value, $direction);
    }

    /**
     * Reads the columns and resolves them like model reads.
     */
    protected function pluckDimensionalValues(Builder $query, string $attribute, array $candidates, string $key): Collection
    {
        $rows = $query->toBase()
            ->select([$key.' as tipi_dimensional_key', $this->qualifyColumn($attribute).' as tipi_dimensional_value'])
            ->get();

        return $rows->mapWithKeys(fn (object $row): array => [
            $row->tipi_dimensional_key => $this->firstDimensionalValue($attribute, $row->tipi_dimensional_value, $candidates),
        ]);
    }

    /**
     * Selects the column and resolves it like model reads.
     */
    protected function selectDimensionalValue(Builder $query, string $attribute, array $candidates, string $as): void
    {
        $query->addSelect($this->qualifyColumn($attribute).' as '.$as);

        self::castSelectedDimensionalValue($query, $as, fn (mixed $raw): mixed => $this->firstDimensionalValue($attribute, $raw, $candidates));
    }

    /**
     * @param  list<string>  $candidates
     */
    private function firstDimensionalValue(string $attribute, mixed $raw, array $candidates): mixed
    {
        $values = $this->decodeDimensionalColumn($attribute, $raw);

        foreach ($candidates as $candidate) {
            if (($values[$candidate] ?? null) !== null) {
                return $values[$candidate];
            }
        }

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    private function decodedDimensionalColumn(string $attribute): array
    {
        if (! array_key_exists($attribute, $this->attributes)) {
            if ($this->exists && ! $this->wasRecentlyCreated && static::preventsAccessingMissingAttributes()) {
                throw new MissingAttributeException($this, $attribute);
            }

            return [];
        }

        $raw = $this->attributes[$attribute];
        $cached = $this->decodedDimensionalValues[$attribute] ?? null;

        if ($cached !== null && $cached[0] === $raw) {
            return $cached[1];
        }

        $values = $this->decodeDimensionalColumn($attribute, $raw);

        $this->decodedDimensionalValues[$attribute] = [$raw, $values];

        return $values;
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeDimensionalColumn(string $attribute, mixed $raw): array
    {
        if ($raw === null || $raw === '') {
            return [];
        }

        if (is_array($raw)) {
            $decoded = $raw;
        } else {
            try {
                $decoded = json_decode((string) $raw, true, flags: JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                throw new MalformedDimensionalValuesException(static::class, $attribute);
            }
        }

        if ($decoded === null) {
            return [];
        }

        if (! is_array($decoded) || ($decoded !== [] && array_is_list($decoded))) {
            throw new MalformedDimensionalValuesException(static::class, $attribute);
        }

        return $decoded;
    }

    /**
     * Coordinates sorted by key, so equal values are stored as equal JSON.
     *
     * @param  array<string, mixed>  $values
     */
    private static function encodeDimensionalColumn(array $values): ?string
    {
        if ($values === []) {
            return null;
        }

        ksort($values, SORT_STRING);

        return json_encode($values, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }
}
