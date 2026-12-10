<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Benchmarks\Dimensions;

use Closure;
use Tipi\ContentDimensions\Benchmarks\Catalog;
use Tipi\ContentDimensions\Contracts\Dimension;
use Tipi\ContentDimensions\Contracts\ValidatesValues;

/**
 * The catalog's locales: de-AT → de → en.
 */
final class LocaleDimension implements Dimension, ValidatesValues
{
    public string $current = 'en';

    public function key(): string
    {
        return 'locale';
    }

    public function current(): string
    {
        return $this->current;
    }

    public function fallbacks(string $value): array
    {
        return Catalog::localeFallbacks($value);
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
        return true;
    }

    public function has(string $value): bool
    {
        return in_array($value, Catalog::locales(), true);
    }
}
