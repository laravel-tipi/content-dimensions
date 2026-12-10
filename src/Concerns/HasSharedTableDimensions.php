<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Concerns;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use JsonException;
use Tipi\ContentDimensions\Config\PolymorphicConfig;
use Tipi\ContentDimensions\Config\SharedTableConfig;
use Tipi\ContentDimensions\Exceptions\InvalidDimensionalModelException;
use Tipi\ContentDimensions\Exceptions\MalformedDimensionalValuesException;
use Tipi\ContentDimensions\Models\DimensionalValue;
use Tipi\ContentDimensions\Schemas\DimensionalValueColumns;
use Tipi\ContentDimensions\Support\JsonValueSql;
use Tipi\ContentDimensions\Support\MorphKeyType;
use Tipi\ContentDimensions\Support\RankedCandidates;
use Tipi\ContentDimensions\Support\StringKeyMorphMany;

/**
 * Stores dimensional values in one table shared by every model that uses
 * it (tipi.content-dimensions.shared): one row per model, attribute and
 * coordinate, the value as JSON.
 *
 * - The rows are the dimensionalValues() relation. with('dimensionalValues')
 *   loads all of them; withDimensionalValues() only those that reads at the
 *   current coordinate need.
 * - Values keep their JSON type, like JSON storage; queries compare them
 *   the same way.
 * - Missing values are never stored: setting null deletes the row.
 * - Rows are deleted with the model (not on soft delete), in one
 *   transaction. There is no foreign key: deletes that bypass the model
 *   leave the rows behind.
 * - The rows are hidden from toArray(); dimensional attributes are
 *   serialized instead.
 *
 * @mixin Model
 */
trait HasSharedTableDimensions
{
    use HasDimensions;
    use LoadsDimensionalRows;

    /**
     * The loaded rows collection that $sharedDimensionalValues indexes.
     */
    private ?Collection $indexedSharedDimensionalRows = null;

    /**
     * @var array<string, array<string, mixed>> coordinate => attribute => value
     */
    private array $sharedDimensionalValues = [];

    /**
     * The rows of this model in the shared table.
     *
     * Constrain it only through withDimensionalValues(): values are read
     * from it, so other partial lists read as missing values.
     *
     * @return MorphMany<DimensionalValue, $this>
     */
    public function dimensionalValues(): MorphMany
    {
        $related = resolve(SharedTableConfig::class)->model;
        $keyType = $this->sharedDimensionalKeyType();
        $keyType->ensureSupports($this);

        // Before any query: some databases reject a key that does not fit
        // the column, others would find nothing or store it silently.
        if ($this->getKey() !== null) {
            $keyType->ensureKey($this);
        }

        if ($keyType !== MorphKeyType::String) {
            return $this->morphMany($related, 'owner');
        }

        $instance = $this->newRelatedInstance($related);
        $table = $instance->getTable();

        return new StringKeyMorphMany($instance->newQuery(), $this, "{$table}.owner_type", "{$table}.owner_id", $this->getKeyName());
    }

    protected function storedDimensionalValue(string $attribute, string $coordinate): mixed
    {
        return $this->sharedDimensionalRows($coordinate)[$coordinate][$attribute] ?? null;
    }

    protected function storedDimensionalValues(): array
    {
        $declared = array_flip($this->getDimensionalAttributes());
        $values = [];

        foreach ($this->sharedDimensionalRows() as $coordinate => $attributes) {
            // Rows of attributes no longer declared are kept, not read.
            $attributes = array_intersect_key($attributes, $declared);

            if ($attributes !== []) {
                $values[$coordinate] = $attributes;
            }
        }

        return $values;
    }

    protected function prepareDimensionalWrite(array $changes): void
    {
        // Rows need the model's key, so they are written after the model.
    }

    /**
     * One upsert writes every set value and one delete removes every
     * cleared one. Each value is its own row, so concurrent writers of
     * different coordinates or attributes never touch the same row, and a
     * row inserted meanwhile is updated instead.
     *
     * The model's row is locked first, so rows are never added for a model
     * that another process deleted: that fails like a foreign key.
     */
    protected function writeDimensionalValues(array $changes): void
    {
        $relation = $this->dimensionalValues();
        $related = $relation->getRelated();

        $this->ensureDimensionalConnection($related);
        $this->lockDimensionalOwnerOrFail();

        $owner = ['owner_type' => $relation->getMorphClass(), 'owner_id' => $relation->getParentKey()];
        $rows = [];
        $cleared = [];

        // Rows in one order, so concurrent writers lock them in one order.
        ksort($changes, SORT_STRING);

        foreach ($changes as $coordinate => $values) {
            $coordinate = (string) $coordinate;

            if (strlen($coordinate) > DimensionalValueColumns::COORDINATE_LENGTH) {
                throw InvalidDimensionalModelException::invalidDeclaration(static::class, "the coordinate [{$coordinate}] is longer than the shared table's ".DimensionalValueColumns::COORDINATE_LENGTH.' characters');
            }

            ksort($values, SORT_STRING);

            foreach ($values as $attribute => $value) {
                if (strlen($attribute) > DimensionalValueColumns::ATTRIBUTE_LENGTH) {
                    throw InvalidDimensionalModelException::invalidDeclaration(static::class, "[{$attribute}] is longer than the shared table's ".DimensionalValueColumns::ATTRIBUTE_LENGTH.' characters');
                }

                if ($value === null) {
                    $cleared[$coordinate][] = $attribute;

                    continue;
                }

                $rows[] = [...$owner, 'attribute' => $attribute, 'coordinate' => $coordinate, 'value' => self::encodeSharedDimensionalValue($value)];
            }
        }

        if ($rows !== []) {
            $related->newQuery()->upsert($rows, ['owner_type', 'owner_id', 'attribute', 'coordinate'], ['value']);
        }

        if ($cleared !== []) {
            $this->dimensionalValues()
                ->where(function (Builder $query) use ($cleared): void {
                    foreach ($cleared as $coordinate => $attributes) {
                        $query->orWhere(fn (Builder $query): Builder => $query->where('coordinate', $coordinate)->whereIn('attribute', $attributes));
                    }
                })
                ->delete();
        }

        if ($this->relationLoaded('dimensionalValues')) {
            $this->setRelation('dimensionalValues', $this->dimensionalValues()->get());
        }
    }

    protected function dimensionalValueSql(Builder $query, string $attribute, array $candidates): array
    {
        return $this->sharedDimensionalValueSql($query, $attribute, $candidates, raw: false);
    }

    protected function rawDimensionalValueSql(Builder $query, string $attribute, array $candidates): array
    {
        return $this->sharedDimensionalValueSql($query, $attribute, $candidates, raw: true);
    }

    protected function dimensionalKeySql(Builder $query, array $value, bool $integer): array
    {
        return [(new JsonValueSql($query->getModel()->getConnection()))->key($value[0], $integer), $value[1]];
    }

    /**
     * Values compare by their JSON type, like JSON storage.
     */
    protected function compareDimensionalSql(Builder $query, array $value, string $operator, string|int|float $operand): array
    {
        return (new JsonValueSql($query->getModel()->getConnection()))->compare($value, $operator, $operand);
    }

    protected function compareDimensionalInSql(Builder $query, array $value, array $operands, bool $not): array
    {
        return (new JsonValueSql($query->getModel()->getConnection()))->compareIn($value, $operands, $not);
    }

    protected function orderDimensionalSql(Builder $query, array $value, string $direction): array
    {
        return (new JsonValueSql($query->getModel()->getConnection()))->order($value, $direction);
    }

    /**
     * Decoded from the stored JSON, like model reads.
     */
    protected function castDimensionalValue(string $attribute, mixed $raw): mixed
    {
        return $this->decodeSharedDimensionalValue($attribute, $raw);
    }

    /**
     * A subquery for the model's value of the attribute at the first
     * candidate that has one: the JSON value (NULL when missing), or with
     * $raw the stored JSON text, for decoding in PHP.
     *
     * @param  Builder<static>  $query
     * @param  non-empty-list<string>  $candidates
     * @return array{0: string, 1: list<mixed>}
     */
    private function sharedDimensionalValueSql(Builder $query, string $attribute, array $candidates, bool $raw): array
    {
        $connection = $query->getModel()->getConnection();
        $grammar = $query->getQuery()->getGrammar();
        $sql = new JsonValueSql($connection);
        $relation = $this->dimensionalValues();
        $related = $relation->getRelated();

        $column = $grammar->wrap($related->qualifyColumn('value'));
        $document = $sql->document($column);
        $owner = $this->sharedDimensionalKeyType()->ownerKeySql($connection, $grammar->wrap($this->getQualifiedKeyName()));

        $value = $connection->query()
            ->from($related->getTable())
            ->selectRaw($raw ? $column : $document)
            ->where($related->qualifyColumn('owner_type'), $relation->getMorphClass())
            ->whereRaw($grammar->wrap($related->qualifyColumn('owner_id'))." = {$owner}")
            ->where($related->qualifyColumn('attribute'), $attribute);

        if (count($candidates) > 1 || $raw) {
            // A JSON null is missing: it must not hide a later candidate.
            $value->whereRaw("{$document} is not null");
        }

        RankedCandidates::apply($value, $related->qualifyColumn('coordinate'), $candidates);

        $value->limit(1);

        return ['('.$value->toSql().')', $value->getBindings()];
    }

    /**
     * Values of the loaded (or lazily loaded) rows.
     *
     * @return array<string, array<string, mixed>> coordinate => attribute => value
     */
    private function sharedDimensionalRows(?string $needed = null): array
    {
        $rows = $this->loadedDimensionalRows($needed);

        if ($rows !== $this->indexedSharedDimensionalRows) {
            $values = [];

            foreach ($rows as $row) {
                $attribute = (string) $row->getAttribute('attribute');
                $value = $this->decodeSharedDimensionalValue($attribute, $row->getAttributes()['value'] ?? null);

                if ($value !== null) {
                    $values[(string) $row->getAttribute('coordinate')][$attribute] = $value;
                }
            }

            $this->sharedDimensionalValues = $values;
            $this->indexedSharedDimensionalRows = $rows;
        }

        return $this->sharedDimensionalValues;
    }

    private function sharedDimensionalKeyType(): MorphKeyType
    {
        return resolve(PolymorphicConfig::class)->resolvedKeyType();
    }

    private function decodeSharedDimensionalValue(string $attribute, mixed $raw): mixed
    {
        if ($raw === null) {
            return null;
        }

        try {
            return json_decode((string) $raw, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new MalformedDimensionalValuesException(static::class, $attribute);
        }
    }

    /**
     * Encoded like JSON storage, so both store the same JSON.
     */
    private static function encodeSharedDimensionalValue(mixed $value): string
    {
        return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }
}
