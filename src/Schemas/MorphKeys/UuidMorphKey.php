<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Schemas\MorphKeys;

use Tipi\DbSchema\Attributes\Column;

/**
 * The owner_id column for UUIDs: CHAR(36) on MySQL, uuid on PostgreSQL.
 */
trait UuidMorphKey
{
    #[Column(type: 'uuid')]
    public string $owner_id;
}
