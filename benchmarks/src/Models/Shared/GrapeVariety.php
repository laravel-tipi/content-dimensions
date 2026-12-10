<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Benchmarks\Models\Shared;

use Tipi\ContentDimensions\Attributes\Dimensional;
use Tipi\ContentDimensions\Benchmarks\Models\GrapeVariety as BaseGrapeVariety;
use Tipi\ContentDimensions\Concerns\HasSharedTableDimensions;
use Tipi\ContentDimensions\Contracts\DimensionalModel;

#[Dimensional('locale', ['name'])]
class GrapeVariety extends BaseGrapeVariety implements DimensionalModel
{
    use HasSharedTableDimensions;
}
