<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Tests\Fixtures\Models;

use Tipi\ContentDimensions\Models\DimensionalValue;

/**
 * A shared model on another connection.
 */
class ElsewhereDimensionalValue extends DimensionalValue
{
    protected $connection = 'secondary';
}
