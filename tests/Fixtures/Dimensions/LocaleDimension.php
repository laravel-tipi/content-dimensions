<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Tests\Fixtures\Dimensions;

use Closure;
use Tipi\ContentDimensions\Contracts\Dimension;

/**
 * de → en, ka → en. Does not implement ValidatesValues, so any
 * well-formed value is accepted.
 */
final class LocaleDimension implements Dimension
{
    private const array FALLBACKS = ['de' => ['en'], 'ka' => ['en']];

    public string $current = 'en';

    public bool $implicitWrites = true;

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
        return self::FALLBACKS[$value] ?? [];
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
        return $this->implicitWrites;
    }
}
