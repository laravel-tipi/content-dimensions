<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Support;

use Illuminate\Database\Connection;
use LogicException;
use Tipi\ContentDimensions\Coordinate;

/**
 * SQL for a dimensional JSON value, per database: a coordinate's member of
 * a JSON storage column, or a whole JSON value of shared storage.
 *
 * member(), first() and document() yield the stored JSON value, or NULL
 * when it is missing (a JSON null counts as missing, like on reads).
 * compare(), compareIn() and order() read that value as a number or as
 * text, so comparisons follow the stored JSON type on every database.
 *
 * @internal
 */
final readonly class JsonValueSql
{
    private string $driver;

    public function __construct(private Connection $connection)
    {
        $this->driver = $connection->getDriverName();

        if (! in_array($this->driver, ['sqlite', 'mysql', 'pgsql'], true)) {
            throw new LogicException("Querying JSON dimensional values is not supported on the [{$this->driver}] database driver.");
        }
    }

    /**
     * The member of a JSON column at a coordinate key. Coordinate keys only
     * hold letters, digits and ".:_|-", so the key is a safe literal of a
     * quoted path member on every database.
     *
     * @param  string  $column  the wrapped column
     */
    public function member(string $column, string $coordinate): string
    {
        if ($coordinate !== '' && ! self::isSafeKey($coordinate)) {
            throw new LogicException("[{$coordinate}] is not a coordinate key.");
        }

        return match ($this->driver) {
            'sqlite' => "json_extract({$column}, '$.\"{$coordinate}\"')",
            'mysql' => "nullif(json_extract({$column}, '$.\"{$coordinate}\"'), json_extract('null', '$'))",
            default => "nullif(({$column})::jsonb -> '{$coordinate}', 'null'::jsonb)",
        };
    }

    /**
     * The first of several values that is not NULL, keeping its JSON type
     * (COALESCE() would lose it on SQLite and MySQL).
     *
     * @param  non-empty-list<string>  $values
     */
    public function first(array $values): string
    {
        if (count($values) === 1) {
            return $values[0];
        }

        return 'case '.implode(' ', array_map(static fn (string $value): string => "when {$value} is not null then {$value}", $values)).' end';
    }

    /**
     * The whole JSON value of a column.
     *
     * @param  string  $column  the wrapped column
     */
    public function document(string $column): string
    {
        return match ($this->driver) {
            'sqlite' => "json_extract({$column}, '$')",
            'mysql' => "nullif(json_extract({$column}, '$'), json_extract('null', '$'))",
            default => "nullif(({$column})::jsonb, 'null'::jsonb)",
        };
    }

    /**
     * A condition comparing a value: numerically when the operand is
     * numeric and the stored value is a number, otherwise as text.
     *
     * @param  array{0: string, 1: list<mixed>}  $value
     * @return array{0: string, 1: list<mixed>}
     */
    public function compare(array $value, string $operator, string|int|float $operand): array
    {
        [$expression, $bindings] = $value;

        // Each use of the expression repeats its bindings.
        $text = $this->text($expression);

        if (! is_numeric($operand) || str_contains($operator, 'like')) {
            return ["{$text} {$operator} ?", [...$bindings, (string) $operand]];
        }

        return [
            "case when {$this->isNumber($expression)} then ({$this->number($expression)} {$operator} {$this->numberPlaceholder()}) else ({$text} {$operator} ?) end",
            [...$bindings, ...$bindings, is_string($operand) ? $operand + 0 : $operand, ...$bindings, (string) $operand],
        ];
    }

    /**
     * A condition testing whether a value is one of the operands, each
     * compared like compare() with "=". A missing value matches neither
     * "in" nor "not in".
     *
     * @param  array{0: string, 1: list<mixed>}  $value
     * @param  non-empty-list<string|int|float>  $operands
     * @return array{0: string, 1: list<mixed>}
     */
    public function compareIn(array $value, array $operands, bool $not): array
    {
        [$expression, $bindings] = $value;

        $numbers = array_values(array_map(
            static fn (string|int|float $operand): int|float => is_string($operand) ? $operand + 0 : $operand,
            array_filter($operands, is_numeric(...)),
        ));
        $texts = array_map(static fn (string|int|float $operand): string => (string) $operand, $operands);
        $list = static fn (array $values, string $placeholder): string => implode(', ', array_fill(0, count($values), $placeholder));

        $in = $numbers === []
            ? ["{$this->text($expression)} in ({$list($texts, '?')})", [...$bindings, ...$texts]]
            : [
                "case when {$this->isNumber($expression)} then ({$this->number($expression)} in ({$list($numbers, $this->numberPlaceholder())})) "
                    ."else ({$this->text($expression)} in ({$list($texts, '?')})) end",
                [...$bindings, ...$bindings, ...$numbers, ...$bindings, ...$texts],
            ];

        return $not ? ["not ({$in[0]})", $in[1]] : $in;
    }

    /**
     * ORDER BY expressions: missing values last, numbers numerically
     * before text, text in the connection's collation.
     *
     * @param  array{0: string, 1: list<mixed>}  $value
     * @return array{0: string, 1: list<mixed>}
     */
    public function order(array $value, string $direction): array
    {
        [$expression, $bindings] = $value;
        $isNumber = $this->isNumber($expression);

        // The expression is used five times; each use repeats its bindings.
        return [
            "case when {$expression} is null then 1 else 0 end, "
                ."case when {$isNumber} then 0 else 1 end, "
                ."case when {$isNumber} then {$this->number($expression)} end {$direction}, "
                ."{$this->text($expression)} {$direction}",
            [...$bindings, ...$bindings, ...$bindings, ...$bindings, ...$bindings],
        ];
    }

    /**
     * The JSON value as a key: an integer, or text, to compare with a key
     * column.
     */
    public function key(string $value, bool $integer): string
    {
        if (! $integer) {
            return $this->text($value);
        }

        return match ($this->driver) {
            'sqlite' => "cast({$value} as integer)",
            'mysql' => "cast(json_unquote({$value}) as signed)",
            default => "({$value} #>> '{}')::bigint",
        };
    }

    private function isNumber(string $value): string
    {
        return match ($this->driver) {
            'sqlite' => "typeof({$value}) in ('integer', 'real')",
            'mysql' => "json_type({$value}) in ('INTEGER', 'UNSIGNED INTEGER', 'DOUBLE', 'DECIMAL')",
            default => "jsonb_typeof({$value}) = 'number'",
        };
    }

    private function number(string $value): string
    {
        return match ($this->driver) {
            'sqlite' => $value,
            'mysql' => "cast(json_unquote({$value}) as decimal(65, 30))",
            default => "({$value} #>> '{}')::numeric",
        };
    }

    /**
     * A placeholder for a number compared with number().
     */
    private function numberPlaceholder(): string
    {
        // SQLite would compare a bound float, sent as text, as text.
        return $this->driver === 'sqlite' ? '(? + 0)' : '?';
    }

    /**
     * The value as text: strings unquoted, other values as JSON. On MySQL
     * in the connection's collation, so JSON values compare and sort like
     * text columns.
     */
    private function text(string $value): string
    {
        if ($this->driver === 'sqlite') {
            return "cast({$value} as text)";
        }

        if ($this->driver === 'pgsql') {
            return "({$value} #>> '{}')";
        }

        $collation = $this->connection->getConfig('collation');

        return is_string($collation) && preg_match('/^utf8mb4_[a-z0-9_]+$/', $collation) === 1
            ? "json_unquote({$value}) collate {$collation}"
            : "json_unquote({$value})";
    }

    private static function isSafeKey(string $coordinate): bool
    {
        return preg_match('/^[A-Za-z0-9._:|-]+$/', $coordinate) === 1 && Coordinate::fromKey($coordinate)->key() === $coordinate;
    }
}
