<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Benchmarks\Models\Table;

use Tipi\ContentDimensions\Benchmarks\Models\DimensionalWine;
use Tipi\ContentDimensions\Concerns\HasTableDimensions;

class Wine extends DimensionalWine
{
    use HasTableDimensions;
}
