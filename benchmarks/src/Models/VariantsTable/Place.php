<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Benchmarks\Models\VariantsTable;

use Illuminate\Database\Eloquent\Relations\HasMany;
use Tipi\ContentDimensions\Attributes\Indexed;
use Tipi\ContentDimensions\Benchmarks\Models\Table\Place as TablePlace;
use Tipi\ContentDimensions\Benchmarks\Models\Table\PlaceDimensionalValue;
use Tipi\ContentDimensions\Concerns\HasVariants;

#[Indexed(['name'])]
class Place extends TablePlace
{
    use HasVariants;

    public function dimensionalValues(): HasMany
    {
        return $this->hasMany(PlaceDimensionalValue::class, 'place_id');
    }
}
