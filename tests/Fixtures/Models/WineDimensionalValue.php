<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Tests\Fixtures\Models;

use Illuminate\Database\Eloquent\Model;

class WineDimensionalValue extends Model
{
    protected $table = 'wine_dimensional_values';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['volume' => 'integer', 'bottle' => 'array'];
    }
}
