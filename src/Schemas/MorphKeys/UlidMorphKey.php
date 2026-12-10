<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Schemas\MorphKeys;

use Tipi\DbSchema\Attributes\Column;

/**
 * The owner_id column for ULIDs: CHAR(26) on MySQL, character(26) on PostgreSQL.
 */
trait UlidMorphKey
{
    #[Column(type: 'ulid')]
    public string $owner_id;
}
