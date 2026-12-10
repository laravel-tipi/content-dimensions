<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Benchmarks\Models\Shared;

use Tipi\ContentDimensions\Attributes\Dimensional;
use Tipi\ContentDimensions\Benchmarks\Models\Place as BasePlace;
use Tipi\ContentDimensions\Concerns\HasSharedTableDimensions;
use Tipi\ContentDimensions\Contracts\DimensionalModel;

#[Dimensional('locale', ['name'])]
class Place extends BasePlace implements DimensionalModel
{
    use HasSharedTableDimensions;
}
