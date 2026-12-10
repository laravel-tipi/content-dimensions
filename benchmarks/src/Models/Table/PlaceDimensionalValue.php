<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Benchmarks\Models\Table;

use Illuminate\Database\Eloquent\Model;

class PlaceDimensionalValue extends Model
{
    protected $table = 'place_dimensional_values';

    protected $guarded = [];

    protected function casts(): array
    {
        return [];
    }
}
