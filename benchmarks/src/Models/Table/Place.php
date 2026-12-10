<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Benchmarks\Models\Table;

use Tipi\ContentDimensions\Attributes\Dimensional;
use Tipi\ContentDimensions\Benchmarks\Models\Place as BasePlace;
use Tipi\ContentDimensions\Concerns\HasTableDimensions;
use Tipi\ContentDimensions\Contracts\DimensionalModel;

#[Dimensional('locale', ['name'])]
class Place extends BasePlace implements DimensionalModel
{
    use HasTableDimensions;
}
