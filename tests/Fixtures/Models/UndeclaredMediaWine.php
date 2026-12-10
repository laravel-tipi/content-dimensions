<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Tests\Fixtures\Models;

use Tipi\ContentDimensions\Relations\DimensionalBelongsToMany;

/**
 * gallery() is built as a dimensional relation without being declared.
 */
class UndeclaredMediaWine extends Wine
{
    public function gallery(): DimensionalBelongsToMany
    {
        return $this->dimensionalBelongsToMany(Media::class, 'wines_media', 'wine_id', 'media_id');
    }
}
