<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Benchmarks\Models\Variants;

use Tipi\ContentDimensions\Attributes\Indexed;
use Tipi\ContentDimensions\Benchmarks\Models\Json\Place as JsonPlace;
use Tipi\ContentDimensions\Concerns\HasVariants;

#[Indexed(['name'])]
class Place extends JsonPlace
{
    use HasVariants;
}
