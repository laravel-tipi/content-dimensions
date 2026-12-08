<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Contracts;

use Closure;

/**
 * Something attribute values can vary by: a locale, a market, a channel.
 *
 * The package keeps no context state of its own: each dimension resolves
 * its current value and scopes changes to it. It never sees how values are
 * organized (trees, contexts, country mappings); a hierarchy is just an
 * ordered fallback chain to it.
 */
interface Dimension
{
    /**
     * The dimension's identifier in declarations, configuration and
     * coordinates. Must match Coordinate::KEY_PATTERN and never change once
     * values are stored under it.
     */
    public function key(): string;

    /**
     * The value in effect right now. Must match Coordinate::VALUE_PATTERN.
     */
    public function current(): string;

    /**
     * The values to try, in order, when nothing is stored at $value. Must
     * not contain $value itself, nor any value twice.
     *
     * @return list<string>
     */
    public function fallbacks(string $value): array;

    /**
     * Run the callback with $value as the current value, restoring the
     * previous value afterwards (also when the callback throws).
     *
     * @template TReturn
     *
     * @param  Closure(): TReturn  $callback
     * @return TReturn
     */
    public function within(string $value, Closure $callback): mixed;

    /**
     * Whether a plain assignment ($model->name = ...) may write at the
     * current value. When false, writes must name the value explicitly.
     */
    public function allowsImplicitWrites(): bool;
}
