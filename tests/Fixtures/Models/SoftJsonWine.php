<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Tests\Fixtures\Models;

use Illuminate\Database\Eloquent\SoftDeletes;

class SoftJsonWine extends JsonWine
{
    use SoftDeletes;

    protected $table = 'soft_json_wines';
}
