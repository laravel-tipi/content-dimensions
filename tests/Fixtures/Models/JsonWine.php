<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Tests\Fixtures\Models;

use Tipi\ContentDimensions\Concerns\HasJsonDimensions;

/**
 * JSON storage: one JSON column per dimensional attribute.
 */
class JsonWine extends BaseWine
{
    use HasJsonDimensions;

    protected $table = 'json_wines';
}
