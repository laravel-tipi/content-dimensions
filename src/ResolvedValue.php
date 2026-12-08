<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions;

/**
 * The outcome of resolving one dimensional attribute at one coordinate,
 * with fallback. Exactly one of isExact(), isFallback() and isMissing()
 * is true.
 */
final readonly class ResolvedValue
{
    /**
     * @param  Coordinate  $requested  The coordinate that was asked for.
     * @param  Coordinate|null  $source  The coordinate the value came from; null when missing.
     */
    public function __construct(
        public string $attribute,
        public Coordinate $requested,
        public ?Coordinate $source,
        public mixed $value,
    ) {}

    /**
     * The value is stored at the requested coordinate.
     */
    public function isExact(): bool
    {
        return $this->source !== null && $this->source->equals($this->requested);
    }

    /**
     * The value came from a fallback coordinate.
     */
    public function isFallback(): bool
    {
        return $this->source !== null && ! $this->source->equals($this->requested);
    }

    /**
     * Neither the requested coordinate nor any fallback has a value.
     */
    public function isMissing(): bool
    {
        return $this->source === null;
    }
}
