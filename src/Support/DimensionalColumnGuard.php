<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Support;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Tipi\ContentDimensions\Exceptions\DimensionalColumnQueryException;

/**
 * Rejects where and order clauses that use a dimensional attribute as a
 * column of the model's table: the column does not exist (table storage),
 * so these queries would fail, and firstOrCreate() would never find the
 * model. JSON paths ("bottle->shape") are left alone.
 *
 * Registered as a global scope, so it sees every clause just before the
 * query runs. withoutGlobalScope(DimensionalColumnGuard::class) skips it.
 */
/**
 * @implements Scope<Model>
 */
final class DimensionalColumnGuard implements Scope
{
    public function apply(Builder $builder, Model $model): void
    {
        $this->guard($builder->getQuery(), DeclarationReader::of($model::class)->attributes, $model->getTable(), $model::class);
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @param  class-string  $model
     */
    private function guard(QueryBuilder $query, array $attributes, string $table, string $model): void
    {
        foreach ($query->wheres as $where) {
            if (($where['type'] ?? null) === 'Nested') {
                $this->guard($where['query'], $attributes, $table, $model);

                continue;
            }

            if (str_starts_with((string) ($where['type'] ?? ''), 'Json')) {
                continue;
            }

            foreach (['column', 'first', 'second'] as $key) {
                $this->check($where[$key] ?? null, $attributes, $table, $model);
            }
        }

        foreach ($query->orders ?? [] as $order) {
            $this->check($order['column'] ?? null, $attributes, $table, $model);
        }
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @param  class-string  $model
     */
    private function check(mixed $column, array $attributes, string $table, string $model): void
    {
        if (! is_string($column)) {
            return;
        }

        $name = str_starts_with($column, "{$table}.") ? substr($column, strlen($table) + 1) : $column;

        if (isset($attributes[$name])) {
            throw new DimensionalColumnQueryException($model, $name);
        }
    }
}
