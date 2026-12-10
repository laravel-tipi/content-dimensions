<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Tests\Fixtures\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;

/**
 * Shared table storage with Ulid keys.
 */
class UlidSharedWine extends SharedWine
{
    use HasUlids;

    protected $table = 'ulid_shared_wines';
}
