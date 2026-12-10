<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Benchmarks\Models;

use Illuminate\Database\Eloquent\Model;

abstract class Brand extends Model
{
    use RelatesWithinCase;

    protected $table = 'brands';

    protected $guarded = [];
}
