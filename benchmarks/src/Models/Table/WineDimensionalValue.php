<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Benchmarks\Models\Table;

use Illuminate\Database\Eloquent\Model;

class WineDimensionalValue extends Model
{
    protected $table = 'wine_dimensional_values';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['bottle_volume' => 'integer', 'gross_weight' => 'integer'];
    }
}
