<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Tests\Fixtures\Models;

use Illuminate\Database\Eloquent\Relations\HasMany;
use Tipi\ContentDimensions\Tests\Fixtures\Concerns\HasReviews;

/**
 * A table storage wine with an extension (HasReviews), on the wines
 * tables.
 */
class ReviewedWine extends Wine
{
    use HasReviews;

    public function dimensionalValues(): HasMany
    {
        return $this->hasMany(WineDimensionalValue::class, 'wine_id');
    }
}
