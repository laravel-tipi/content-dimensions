<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Tests\Fixtures\Models;

use Illuminate\Database\Eloquent\Model;
use Tipi\ContentDimensions\Concerns\HasJsonDimensions;
use Tipi\ContentDimensions\Contracts\DimensionalModel;
use Tipi\ContentDimensions\Relations\DimensionalMorphToMany;
use Tipi\ContentDimensions\Tests\Fixtures\Attributes\Marketable;

/**
 * The inverse side of BaseWine::tags(): wines() is dimensional too (a
 * model with dimensional relations only).
 */
#[Marketable(['wines'])]
class Tag extends Model implements DimensionalModel
{
    use HasJsonDimensions;

    protected $table = 'tags';

    protected $guarded = [];

    public $timestamps = false;

    public function wines(): DimensionalMorphToMany
    {
        return $this->dimensionalMorphedByMany(Wine::class, 'taggable');
    }
}
