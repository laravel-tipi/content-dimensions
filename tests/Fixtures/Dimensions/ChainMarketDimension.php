<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Tests\Fixtures\Dimensions;

use Closure;
use Tipi\ContentDimensions\Contracts\Dimension;

/**
 * A market tree of any depth for benchmarks: m0 → m1 → … → default.
 */
final class ChainMarketDimension implements Dimension
{
    public static int $depth = 4;

    public string $current = 'm0';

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
        $chain = array_map(static fn (int $level): string => "m{$level}", range(0, self::$depth - 2));
        $chain[] = 'default';
        $position = array_search($value, $chain, true);

        return $position === false ? [] : array_slice($chain, $position + 1);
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
}
