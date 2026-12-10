<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Benchmarks\Models\VariantsTable;

use Illuminate\Database\Eloquent\Relations\HasMany;
use Tipi\ContentDimensions\Attributes\Copied;
use Tipi\ContentDimensions\Attributes\Indexed;
use Tipi\ContentDimensions\Attributes\Required;
use Tipi\ContentDimensions\Benchmarks\Models\Table\Wine as TableWine;
use Tipi\ContentDimensions\Benchmarks\Models\Table\WineDimensionalValue;
use Tipi\ContentDimensions\Concerns\HasVariants;

/**
 * Table storage with resolved variants: listings filter and sort by name
 * and bottle volume, and search the short description.
 */
#[Indexed(['name', 'bottle_volume' => 'integer'])]
#[Copied(['short_description'])]
#[Required(['name'])]
class Wine extends TableWine
{
    use HasVariants;

    public function dimensionalValues(): HasMany
    {
        return $this->hasMany(WineDimensionalValue::class, 'wine_id');
    }
}
