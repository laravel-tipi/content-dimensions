<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Benchmarks\Models;

use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Tipi\ContentDimensions\Attributes\Dimensional;
use Tipi\ContentDimensions\Contracts\DimensionalModel;

/**
 * The declarations of the package's cases (WineAttributes::LOCALE,
 * MARKET, MARKET_LOCALE), and media varying by market: images(),
 * videos() and files() fall back separately.
 */
#[Dimensional('locale', [
    'name', 'oak_details', 'winemakers_notes', 'eye', 'nose', 'palate', 'body', 'finish',
    'ageing_potential', 'perceived_acidity', 'perceived_tannins', 'food_pairings',
    'short_description', 'long_description',
    'bottle_type', 'bottle_shape', 'bottle_name', 'bottle_closure',
])]
#[Dimensional('market', ['bottle_volume', 'gross_weight', 'bottle_type', 'bottle_shape', 'bottle_name', 'bottle_closure', 'media'])]
abstract class DimensionalWine extends Wine implements DimensionalModel
{
    public function media(): BelongsToMany
    {
        return $this->dimensionalBelongsToMany(Media::class, 'media_wine', 'wine_id', 'media_id')
            ->withPivot('collection', 'sort_order')
            ->orderByPivot('sort_order');
    }
}
