<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Tests\Fixtures\Models;

use Illuminate\Database\Eloquent\SoftDeletes;

class SoftSharedWine extends SharedWine
{
    use SoftDeletes;

    protected $table = 'soft_shared_wines';
}
