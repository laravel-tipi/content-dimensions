<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Tests\Fixtures\Models;

class ElsewhereWineDimensionalValue extends WineDimensionalValue
{
    protected $connection = 'secondary';
}
