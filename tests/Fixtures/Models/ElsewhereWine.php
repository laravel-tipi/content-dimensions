<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Tests\Fixtures\Models;

use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Its rows are on another connection.
 */
class ElsewhereWine extends Wine
{
    public function dimensionalValues(): HasMany
    {
        return $this->hasMany(ElsewhereWineDimensionalValue::class, 'wine_id');
    }
}
