<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Tests\Fixtures\Models;

use Tipi\ContentDimensions\Attributes\Copied;
use Tipi\ContentDimensions\Attributes\Indexed;
use Tipi\ContentDimensions\Attributes\Required;
use Tipi\ContentDimensions\Concerns\HasVariants;

/**
 * JsonWine with resolved variants (JSON storage): name and volume indexed,
 * bottle_name copied, a name required.
 */
#[Indexed(['name', 'volume' => 'integer'])]
#[Copied(['bottle_name'])]
#[Required(['name'])]
class VariantJsonWine extends JsonWine
{
    use HasVariants;
}
