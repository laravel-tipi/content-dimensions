<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * One value of shared table storage: one attribute of one model at one
 * coordinate. The value is JSON, so it keeps its type.
 *
 * Rows are written by the dimensional models; use this model to read them
 * across models (reports, exports), not to change them.
 *
 * Extend it and set [tipi.content-dimensions.shared.model] to use another
 * table or connection: the package reads, writes and declares the model's
 * table.
 *
 * @property string $owner_type
 * @property int|string $owner_id
 * @property string $attribute
 * @property string $coordinate
 * @property mixed $value
 */
class DimensionalValue extends Model
{
    protected $table = 'dimensional_values';

    protected $guarded = [];

    /**
     * @return MorphTo<Model, $this>
     */
    public function owner(): MorphTo
    {
        return $this->morphTo();
    }

    protected function casts(): array
    {
        return ['value' => 'json'];
    }
}
