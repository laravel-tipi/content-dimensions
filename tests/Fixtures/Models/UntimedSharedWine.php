<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Tests\Fixtures\Models;

class UntimedSharedWine extends SharedWine
{
    public $timestamps = false;

    protected $table = 'untimed_shared_wines';
}
