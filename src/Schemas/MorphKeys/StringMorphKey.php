<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Schemas\MorphKeys;

use Tipi\ContentDimensions\Support\MorphKeyType;
use Tipi\DbSchema\Attributes\Column;

/**
 * The owner_id column for any key, stored as a string of at most 64
 * characters: for models that mix integer, UUID, ULID or other keys.
 */
trait StringMorphKey
{
    #[Column(length: MorphKeyType::STRING_LENGTH)]
    public string $owner_id;
}
