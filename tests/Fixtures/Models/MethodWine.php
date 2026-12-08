<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Tests\Fixtures\Models;

class MethodWine
{
    /**
     * @return array<string, list<string>>
     */
    public static function dimensionalAttributes(): array
    {
        return [
            'name' => ['locale'],
            'bottle_name' => ['locale', 'market'],
            'volume' => ['market'],
        ];
    }
}
