<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Tests\Fixtures\Models;

use Illuminate\Database\Eloquent\SoftDeletes;

class SoftWine extends Wine
{
    use SoftDeletes;

    protected $table = 'soft_wines';
}
