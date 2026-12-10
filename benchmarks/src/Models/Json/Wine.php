<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Benchmarks\Models\Json;

use Tipi\ContentDimensions\Benchmarks\Models\DimensionalWine;
use Tipi\ContentDimensions\Concerns\HasJsonDimensions;

class Wine extends DimensionalWine
{
    use HasJsonDimensions;
}
