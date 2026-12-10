<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Tests\Fixtures\Models;

use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Tipi\ContentDimensions\Tests\Fixtures\Attributes\Marketable;

/**
 * gallery() is declared dimensional, but built with belongsToMany().
 */
#[Marketable(['bottle_name', 'back_label', 'volume', 'bottle', 'media', 'gallery'])]
class PlainMediaWine extends Wine
{
    public function gallery(): BelongsToMany
    {
        return $this->belongsToMany(Media::class, 'wines_media', 'wine_id', 'media_id');
    }
}
