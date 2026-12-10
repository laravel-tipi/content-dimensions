<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Benchmarks\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Application settings, read on every request (through the cache).
 */
class Setting extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['value' => 'json'];
    }
}
