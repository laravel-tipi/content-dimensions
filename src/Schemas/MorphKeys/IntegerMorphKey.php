<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Schemas\MorphKeys;

use Tipi\DbSchema\Attributes\ForeignId;

/**
 * The owner_id column for integers: BIGINT UNSIGNED on MySQL, bigint on PostgreSQL, integer on SQLite.
 */
trait IntegerMorphKey
{
    #[ForeignId]
    public int $owner_id;
}
