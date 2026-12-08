<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Tests\Fixtures\Models;

use Illuminate\Database\Eloquent\Model;
use Tipi\ContentDimensions\Concerns\HasTableDimensions;
use Tipi\ContentDimensions\Contracts\DimensionalModel;
use Tipi\ContentDimensions\Tests\Fixtures\Attributes\Marketable;
use Tipi\ContentDimensions\Tests\Fixtures\Attributes\Translatable;

/**
 * abv: plain column; name: locale; volume, bottle: market;
 * bottle_name, back_label: market and locale.
 *
 * Its rows (wine_dimensional_values) have a foreign key without cascade.
 */
#[Translatable(['name', 'bottle_name', 'back_label'])]
#[Marketable(['bottle_name', 'back_label', 'volume', 'bottle'])]
class Wine extends Model implements DimensionalModel
{
    use HasTableDimensions;

    protected $table = 'wines';

    protected $guarded = [];
}
