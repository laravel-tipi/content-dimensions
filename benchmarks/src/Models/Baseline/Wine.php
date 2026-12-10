<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Benchmarks\Models\Baseline;

use Tipi\ContentDimensions\Benchmarks\Models\Wine as BaseWine;

/**
 * Without the package: every attribute is a column.
 */
class Wine extends BaseWine
{
    protected function casts(): array
    {
        return [...parent::casts(), 'bottle_volume' => 'integer', 'gross_weight' => 'integer'];
    }
}
