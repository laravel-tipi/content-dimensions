<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Contracts;

/**
 * Optional for a Dimension: its values and labels, for interfaces that
 * let people choose one (a market picker in an editor, say). Dimensions
 * whose values can't be listed (free-form channels, say) don't implement
 * it. DimensionRegistry::values() reads it.
 */
interface ListsValues
{
    /**
     * The dimension's name for people: "Market".
     */
    public function label(): string;

    /**
     * Every value, in display order, with its label for people:
     * ['default' => 'All markets', 'russia' => 'Russia'].
     *
     * @return array<string, string>
     */
    public function values(): array;
}
