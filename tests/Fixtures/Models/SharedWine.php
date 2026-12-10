<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Tests\Fixtures\Models;

use Tipi\ContentDimensions\Concerns\HasSharedTableDimensions;

/**
 * Shared table storage: rows in the package's dimensional_values table.
 */
class SharedWine extends BaseWine
{
    use HasSharedTableDimensions;

    protected $table = 'shared_wines';
}
