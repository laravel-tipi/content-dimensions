<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Relations;

use Tipi\ContentDimensions\Coordinate;

/**
 * A relation whose related rows vary by dimensions, with fallback: it
 * reads the rows at the first candidate coordinate that has any.
 */
interface DimensionalRelation
{
    /**
     * What the relation varies by: the declared relation (the method that
     * built it, even when another method refines it: images() built from
     * media()), or, when variesByAttribute(), the dimensional foreign key
     * attribute (belongsTo, morphTo).
     */
    public function getDimensionalName(): string;

    public function variesByAttribute(): bool;

    /**
     * The coordinate the relation reads at.
     */
    public function getReadCoordinate(): Coordinate;

    /**
     * The related models (or model) read at the coordinate, with fallback.
     *
     * @return mixed
     */
    public function getResults();

    /**
     * Read and write at the given values (the current values filling the
     * rest) instead of the current coordinate.
     *
     * @param  array<string, string>|Coordinate  $at
     * @return $this
     */
    public function at(array|Coordinate $at): static;
}
