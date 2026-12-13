<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Tests\Fixtures\Dimensions;

use Closure;
use Tipi\ContentDimensions\Contracts\Dimension;
use Tipi\ContentDimensions\Contracts\ListsValues;
use Tipi\ContentDimensions\Contracts\ValidatesValues;

/**
 * Nested markets, as a Markets module would flatten them into chains:
 * germany → eu → europe → default; russia → default; usa → default.
 */
final class MarketDimension implements Dimension, ListsValues, ValidatesValues
{
    private const array PARENTS = [
        'germany' => 'eu',
        'eu' => 'europe',
        'europe' => 'default',
        'russia' => 'default',
        'usa' => 'default',
        'default' => null,
    ];

    public string $current = 'default';

    public bool $implicitWrites = false;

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
        $chain = [];

        for ($parent = self::PARENTS[$value] ?? null; $parent !== null; $parent = self::PARENTS[$parent]) {
            $chain[] = $parent;
        }

        return $chain;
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

    public function has(string $value): bool
    {
        return array_key_exists($value, self::PARENTS);
    }

    public function label(): string
    {
        return 'Market';
    }

    public function values(): array
    {
        return ['default' => 'All markets', 'europe' => 'Europe', 'eu' => 'European Union', 'germany' => 'Germany', 'russia' => 'Russia', 'usa' => 'United States'];
    }
}
