<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Benchmarks\Dimensions;

use Closure;
use Tipi\ContentDimensions\Benchmarks\Catalog;
use Tipi\ContentDimensions\Contracts\Dimension;
use Tipi\ContentDimensions\Contracts\ValidatesValues;

/**
 * The catalog's nested markets.
 */
final class MarketDimension implements Dimension, ValidatesValues
{
    public string $current = 'default';

    public function key(): string
    {
        return 'market';
    }

    public function current(): string
    {
        return $this->current;
    }

    public function fallbacks(string $value): array
    {
        return Catalog::marketFallbacks($value);
    }

    public function within(string $value, Closure $callback): mixed
    {
        $previous = $this->current;
        $this->current = $value;

        try {
            return $callback();
        } finally {
            $this->current = $previous;
        }
    }

    public function allowsImplicitWrites(): bool
    {
        return false;
    }

    public function has(string $value): bool
    {
        return array_key_exists($value, Catalog::PARENTS);
    }
}
