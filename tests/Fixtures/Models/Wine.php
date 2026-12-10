<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Tests\Fixtures\Models;

use Tipi\ContentDimensions\Concerns\HasTableDimensions;

/**
 * Table storage. Its rows (wine_dimensional_values) have a foreign key
 * without cascade.
 */
class Wine extends BaseWine
{
    use HasTableDimensions;

    protected $table = 'wines';
}
