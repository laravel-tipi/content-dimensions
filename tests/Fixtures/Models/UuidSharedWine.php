<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Tests\Fixtures\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;

/**
 * Shared table storage with Uuid keys.
 */
class UuidSharedWine extends SharedWine
{
    use HasUuids;

    protected $table = 'uuid_shared_wines';
}
