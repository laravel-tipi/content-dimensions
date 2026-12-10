<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Tests\Fixtures\Models;

use Tipi\ContentDimensions\Attributes\Indexed;
use Tipi\ContentDimensions\Attributes\Required;
use Tipi\ContentDimensions\Concerns\HasVariants;

/**
 * UlidSharedWine with resolved variants (shared storage with ULID keys).
 */
#[Indexed(['name', 'volume' => 'integer'])]
#[Required(['name'])]
class VariantUlidSharedWine extends UlidSharedWine
{
    use HasVariants;
}
