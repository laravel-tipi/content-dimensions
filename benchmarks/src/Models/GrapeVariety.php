<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Benchmarks\Models;

use Illuminate\Database\Eloquent\Model;

abstract class GrapeVariety extends Model
{
    use RelatesWithinCase;

    protected $table = 'grape_varieties';

    protected $guarded = [];
}
