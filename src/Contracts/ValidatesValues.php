<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Contracts;

/**
 * Optional for a Dimension: explicitly given values (coordinates, within())
 * are checked against it, so a typo fails instead of reading nothing.
 */
interface ValidatesValues
{
    public function has(string $value): bool;
}
