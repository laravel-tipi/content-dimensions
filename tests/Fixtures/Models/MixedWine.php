<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Tests\Fixtures\Models;

use Tipi\ContentDimensions\Tests\Fixtures\Attributes\Translatable;

#[Translatable(['name', 'bottle_name'])]
class MixedWine
{
    /**
     * @return array<string, list<string>>
     */
    public static function dimensionalAttributes(): array
    {
        return ['volume' => ['market']];
    }
}
