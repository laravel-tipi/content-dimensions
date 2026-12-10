<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Benchmarks\Models;

use Illuminate\Database\Eloquent\Model;

class Media extends Model
{
    protected $table = 'media';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['size' => 'integer', 'width' => 'integer', 'height' => 'integer', 'duration' => 'integer'];
    }
}
