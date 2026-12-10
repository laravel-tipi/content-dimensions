<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Benchmarks\Models\Variants;

use Tipi\ContentDimensions\Attributes\Copied;
use Tipi\ContentDimensions\Attributes\Indexed;
use Tipi\ContentDimensions\Attributes\Required;
use Tipi\ContentDimensions\Benchmarks\Models\Json\Wine as JsonWine;
use Tipi\ContentDimensions\Concerns\HasVariants;

/**
 * JSON storage with resolved variants: listings filter and sort by name
 * and bottle volume, and search the short description.
 */
#[Indexed(['name', 'bottle_volume' => 'integer'])]
#[Copied(['short_description'])]
#[Required(['name'])]
class Wine extends JsonWine
{
    use HasVariants;
}
