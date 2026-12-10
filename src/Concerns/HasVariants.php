<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Concerns;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\JoinClause;
use Tipi\ContentDimensions\Coordinate;
use Tipi\ContentDimensions\Exceptions\UnservedContextException;
use Tipi\ContentDimensions\Variants\Materializer;
use Tipi\ContentDimensions\Variants\VariantBatch;
use Tipi\ContentDimensions\Variants\VariantLoader;
use Tipi\ContentDimensions\Variants\VariantRegistry;
use Tipi\ContentDimensions\Variants\VariantScope;
use Tipi\ContentDimensions\Variants\VariantTable;

/**
 * Resolved variants for a dimensional model: for every served context, what
 * a read there shows is stored (fallback already applied), so reads and
 * queries use ordinary indexed columns. List the model in
 * tipi.content-dimensions.variants.models; its tables are declared with
 * laravel-tipi/db-schema.
 *
 * - Saves update the variants in the same transaction; a model deleted
 *   for good loses them.
 * - Models a query fetched together read each value at the coordinate
 *   their variant names, with no fallback: their variants load together,
 *   at the first read. A model fetched alone resolves its loaded values,
 *   which costs less than loading its variant.
 * - A model exists only where it has its #[Required] attributes.
 * - whereDimensional(), whereDimensionalIn(), orderByDimensional() and the
 *   like (with fallback) compare copied attributes (#[Indexed],
 *   #[Copied]) by their variant column, using its index.
 *
 * Reads at a context that isn't served throw UnservedContextException,
 * unless variants.unserved is "resolve".
 *
 * @mixin Model
 */
trait HasVariants
{
    /**
     * Loaded variants: context key => attribute => the coordinate key its
     * value comes from (null: no value).
     *
     * @var array<string, array<string, string|null>>
     */
    private array $loadedVariants = [];

    public static function bootHasVariants(): void
    {
        static::addGlobalScope(new VariantScope);
    }

    /**
     * Where the attribute's value at the coordinate comes from: [true,
     * coordinate key or null] from the variant, loaded with the models
     * fetched together; or [false, null] when the value is resolved at read
     * time instead: for a model fetched alone, and at an unserved context
     * when reads resolve it.
     *
     * @return array{0: bool, 1: string|null}
     *
     * @throws UnservedContextException
     *
     * @internal Called by HasDimensions.
     */
    public function variantSource(string $attribute, Coordinate $coordinate): array
    {
        if (isset($this->loadedVariants[$coordinate->key()])) {
            return [true, $this->loadedVariants[$coordinate->key()][$attribute] ?? null];
        }

        $table = app(VariantRegistry::class)->layout(static::class)->tableOf($attribute);

        $batch = VariantBatch::for($this);

        if ($batch === null || count($batch->models) === 1) {
            // One model: resolving its loaded values costs less than loading
            // its variant (only the context must be served).
            app(VariantLoader::class)->context(static::class, $table, $coordinate);

            return [false, null];
        }

        $batch->load($coordinate->key(), $coordinate->values());

        if (isset($this->loadedVariants[$coordinate->key()])) {
            return [true, $this->loadedVariants[$coordinate->key()][$attribute] ?? null];
        }

        $found = app(VariantLoader::class)->loadOne($this, $table, $coordinate);

        return $found === null ? [false, null] : [true, $found[$attribute] ?? null];
    }

    /**
     * The variants table holding the attribute's copied column, and the ids
     * of the context (the given values, the current ones filling the rest;
     * null ids: nothing was materialized there yet). Null when the
     * attribute isn't copied, or the context isn't served and queries
     * resolve it.
     *
     * @param  array<string, string>|Coordinate  $at
     * @return array{0: VariantTable, 1: string, 2: array<string, int>|null}|null [table, context key, column => id]
     *
     * @throws UnservedContextException
     *
     * @internal Called by HasDimensions.
     */
    public function variantQueryTarget(string $attribute, array|Coordinate $at): ?array
    {
        $table = app(VariantRegistry::class)->layout(static::class)->tableOf($attribute);

        if (! $table->isCopied($attribute)) {
            return null;
        }

        $context = app(VariantLoader::class)->context(static::class, $table, $at);

        return $context === null ? null : [$table, $context[0], $context[1]];
    }

    /**
     * Compare the attribute's copied column: the model's key in the owners
     * of the variants that match, which the database computes once (also
     * in OR groups) and can drive from the attribute's index. The
     * condition uses "{column}" for the column.
     *
     * @param  array{0: VariantTable, 1: string, 2: array<string, int>|null}  $target
     * @param  list<mixed>  $bindings
     * @return array{0: string, 1: list<mixed>}
     *
     * @internal Called by HasDimensions.
     */
    public function variantConditionSql(Builder $query, string $attribute, array $target, string $condition, array $bindings, bool $negate = false): array
    {
        [$table, $key, $ids] = $target;

        if ($ids === null) {
            // Served, but nothing was ever materialized there: no values.
            return [$negate ? '1 = 1' : '1 = 0', []];
        }

        $grammar = $query->getQuery()->getGrammar();
        $alias = $table->alias($key);
        $context = implode(' and ', array_map(static fn (string $column): string => $grammar->wrap("{$alias}.{$column}").' = ?', array_keys($ids)));

        return [
            $grammar->wrap($this->getQualifiedKeyName()).($negate ? ' not in' : ' in').' (select '.$grammar->wrap("{$alias}.{$table->ownerColumn}")
                .' from '.$grammar->wrapTable($table->name).' as '.$grammar->wrap($alias)
                ." where {$context} and ".str_replace('{column}', $grammar->wrap("{$alias}.{$attribute}"), $condition).')',
            [...array_values($ids), ...$bindings],
        ];
    }

    /**
     * Order by the attribute's copied column, joined once per variants table
     * and context: an inner join for a table with required attributes (its
     * rows exist for every model the query finds), a left join otherwise.
     * Missing values sort last; a required attribute is never missing, so
     * its index orders the query.
     *
     * @param  Builder<static>  $query
     * @param  array{0: VariantTable, 1: string, 2: array<string, int>|null}  $target
     * @return array{0: string, 1: list<mixed>}|null Null when nothing is materialized at the context.
     *
     * @internal Called by HasDimensions.
     */
    public function variantOrderSql(Builder $query, string $attribute, array $target, string $direction): ?array
    {
        [$table, $key, $ids] = $target;

        if ($ids === null) {
            return null;
        }

        $alias = $table->alias($key);
        $joined = false;

        foreach ($query->getQuery()->joins ?? [] as $join) {
            $joined = $joined || $join->table === "{$table->name} as {$alias}";
        }

        if (! $joined) {
            // The joined columns must not replace the model's own.
            if ($query->getQuery()->columns === null) {
                $query->select($query->qualifyColumn('*'));
            }

            $query->join("{$table->name} as {$alias}", function (JoinClause $join) use ($alias, $table, $ids): void {
                $join->on("{$alias}.{$table->ownerColumn}", '=', $this->getQualifiedKeyName());

                foreach ($ids as $column => $id) {
                    $join->where("{$alias}.{$column}", '=', $id);
                }
            }, type: $table->required === [] ? 'left' : 'inner');
        }

        $column = $query->getQuery()->getGrammar()->wrap("{$alias}.{$attribute}");

        return match (true) {
            in_array($attribute, $table->required, true) => ["{$column} {$direction}", []],
            $query->getConnection()->getDriverName() === 'pgsql' => ["{$column} {$direction} nulls last", []],
            default => ["case when {$column} is null then 1 else 0 end, {$column} {$direction}", []],
        };
    }

    /**
     * The attribute's copied value as a scalar subquery: what dimensional
     * belongsTo relations compare their key with.
     *
     * @param  array{0: VariantTable, 1: string, 2: array<string, int>|null}  $target
     * @return array{0: string, 1: list<mixed>}
     *
     * @internal Called by HasDimensions.
     */
    public function variantValueSql(Builder $query, string $attribute, array $target): array
    {
        [$table, $key, $ids] = $target;

        if ($ids === null) {
            return ['null', []];
        }

        $grammar = $query->getQuery()->getGrammar();
        $alias = $table->alias($key);
        $context = implode(' and ', array_map(static fn (string $column): string => $grammar->wrap("{$alias}.{$column}").' = ?', array_keys($ids)));

        return [
            '(select '.$grammar->wrap("{$alias}.{$attribute}").' from '.$grammar->wrapTable($table->name).' as '.$grammar->wrap($alias)
                .' where '.$grammar->wrap("{$alias}.{$table->ownerColumn}").' = '.$grammar->wrap($this->getQualifiedKeyName())." and {$context})",
            array_values($ids),
        ];
    }

    /**
     * Forget the loaded variants: the next read loads them again, on its own.
     *
     * @internal Called by HasDimensions when the model is refreshed.
     */
    public function forgetVariants(): void
    {
        $this->loadedVariants = [];
        VariantBatch::forget($this);
    }

    /**
     * @param  array<string, string|null>  $sources  Attribute => coordinate key.
     *
     * @internal Called by VariantLoader.
     */
    public function rememberVariant(string $context, array $sources): void
    {
        $this->loadedVariants[$context] = $sources;
    }

    /**
     * Recompute the variants the written changes affect.
     *
     * @param  array<string, array<string, mixed>>  $changes  Coordinate key => attribute => value.
     *
     * @internal Called by HasDimensions once the changes are written.
     */
    public function materializeVariants(array $changes): void
    {
        $this->loadedVariants = [];

        app(Materializer::class)->materialize($this, $changes);
    }

    /**
     * @internal Called by HasDimensions when the model is deleted for good.
     */
    public function deleteVariants(): void
    {
        $this->loadedVariants = [];

        app(Materializer::class)->forget($this);
    }
}
