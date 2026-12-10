<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Tests\Fixtures\Models;

use Illuminate\Database\Eloquent\Relations\HasMany;
use Tipi\ContentDimensions\Attributes\Copied;
use Tipi\ContentDimensions\Attributes\Indexed;
use Tipi\ContentDimensions\Attributes\Required;
use Tipi\ContentDimensions\Concerns\HasVariants;

/**
 * Wine with resolved variants (table storage): name and volume indexed,
 * bottle_name copied, a name required.
 */
#[Indexed(['name', 'volume' => 'integer'])]
#[Copied(['bottle_name'])]
#[Required(['name'])]
class VariantWine extends Wine
{
    use HasVariants;

    /**
     * The rows of Wine (wine_dimensional_values).
     */
    public function dimensionalValues(): HasMany
    {
        return $this->hasMany(WineDimensionalValue::class, 'wine_id');
    }
}
