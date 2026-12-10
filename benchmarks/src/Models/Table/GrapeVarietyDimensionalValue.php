<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Benchmarks\Models\Table;

use Illuminate\Database\Eloquent\Model;

class GrapeVarietyDimensionalValue extends Model
{
    protected $table = 'grape_variety_dimensional_values';

    protected $guarded = [];

    protected function casts(): array
    {
        return [];
    }
}
