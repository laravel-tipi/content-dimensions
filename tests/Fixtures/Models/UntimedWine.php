<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Tests\Fixtures\Models;

class UntimedWine extends Wine
{
    public $timestamps = false;

    protected $table = 'untimed_wines';
}
