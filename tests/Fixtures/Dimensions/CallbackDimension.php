<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Tests\Fixtures\Dimensions;

use Closure;
use Tipi\ContentDimensions\Contracts\Dimension;

/**
 * A dimension built from values, for testing how the package treats
 * implementations that break the contract.
 */
final readonly class CallbackDimension implements Dimension
{
    /**
     * @param  Closure(string): array<mixed>  $fallbacks
     */
    public function __construct(
        private string $key,
        private string $current = 'a',
        private ?Closure $fallbacks = null,
        private bool $implicitWrites = true,
    ) {}

    public function key(): string
    {
        return $this->key;
    }

    public function current(): string
    {
        return $this->current;
    }

    public function fallbacks(string $value): array
    {
        return $this->fallbacks === null ? [] : ($this->fallbacks)($value);
    }

    public function within(string $value, Closure $callback): mixed
    {
        return $callback();
    }

    public function allowsImplicitWrites(): bool
    {
        return $this->implicitWrites;
    }
}
