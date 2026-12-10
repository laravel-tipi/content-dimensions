<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Benchmarks\Models\Shared;

use Tipi\ContentDimensions\Benchmarks\Models\DimensionalWine;
use Tipi\ContentDimensions\Concerns\HasSharedTableDimensions;

class Wine extends DimensionalWine
{
    use HasSharedTableDimensions;
}
