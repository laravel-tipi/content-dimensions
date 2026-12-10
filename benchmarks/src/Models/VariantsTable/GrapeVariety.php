<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Benchmarks\Models\VariantsTable;

use Illuminate\Database\Eloquent\Relations\HasMany;
use Tipi\ContentDimensions\Attributes\Indexed;
use Tipi\ContentDimensions\Benchmarks\Models\Table\GrapeVariety as TableGrapeVariety;
use Tipi\ContentDimensions\Benchmarks\Models\Table\GrapeVarietyDimensionalValue;
use Tipi\ContentDimensions\Concerns\HasVariants;

#[Indexed(['name'])]
class GrapeVariety extends TableGrapeVariety
{
    use HasVariants;

    public function dimensionalValues(): HasMany
    {
        return $this->hasMany(GrapeVarietyDimensionalValue::class, 'grape_variety_id');
    }
}
