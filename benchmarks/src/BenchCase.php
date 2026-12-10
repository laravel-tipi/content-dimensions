<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Benchmarks;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * What a benchmark run measures: the application without the package
 * (baseline), or with one of the package's storages, or with JSON
 * storage and resolved variants.
 */
enum BenchCase: string
{
    case Baseline = 'baseline';
    case Table = 'table';
    case Json = 'json';
    case Shared = 'shared';
    case Variants = 'variants';
    case VariantsTable = 'variants_table';

    public static function current(): self
    {
        return self::from((string) (getenv('BENCH_CASE') ?: 'baseline'));
    }

    /**
     * How the case stores the authored values: the variants cases store
     * them like JSON or table storage, plus the variants tables.
     */
    public function storage(): self
    {
        return match ($this) {
            self::Variants => self::Json,
            self::VariantsTable => self::Table,
            default => $this,
        };
    }

    /**
     * Whether the case adds resolved variants to its storage.
     */
    public function hasVariants(): bool
    {
        return $this === self::Variants || $this === self::VariantsTable;
    }

    public function isDimensional(): bool
    {
        return $this !== self::Baseline;
    }

    /**
     * The case's class of a catalog model: Wine, Brand, GrapeVariety, Place.
     *
     * @return class-string<Model>
     */
    public function model(string $name): string
    {
        return __NAMESPACE__.'\\Models\\'.Str::studly($this->value).'\\'.$name;
    }
}
