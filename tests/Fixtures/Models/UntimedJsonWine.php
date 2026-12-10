<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Tests\Fixtures\Models;

class UntimedJsonWine extends JsonWine
{
    public $timestamps = false;

    protected $table = 'untimed_json_wines';
}
