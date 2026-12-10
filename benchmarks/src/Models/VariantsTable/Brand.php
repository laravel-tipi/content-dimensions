<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Benchmarks\Models\VariantsTable;

use Illuminate\Database\Eloquent\Relations\HasMany;
use Tipi\ContentDimensions\Attributes\Indexed;
use Tipi\ContentDimensions\Benchmarks\Models\Table\Brand as TableBrand;
use Tipi\ContentDimensions\Benchmarks\Models\Table\BrandDimensionalValue;
use Tipi\ContentDimensions\Concerns\HasVariants;

#[Indexed(['name'])]
class Brand extends TableBrand
{
    use HasVariants;

    public function dimensionalValues(): HasMany
    {
        return $this->hasMany(BrandDimensionalValue::class, 'brand_id');
    }
}
