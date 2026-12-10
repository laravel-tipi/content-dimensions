<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Benchmarks\Models\Variants;

use Tipi\ContentDimensions\Attributes\Indexed;
use Tipi\ContentDimensions\Benchmarks\Models\Json\GrapeVariety as JsonGrapeVariety;
use Tipi\ContentDimensions\Concerns\HasVariants;

#[Indexed(['name'])]
class GrapeVariety extends JsonGrapeVariety
{
    use HasVariants;
}
