<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Benchmarks\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Countries, regions and appellations: a region's parent is its country,
 * an appellation's its region.
 */
abstract class Place extends Model
{
    use RelatesWithinCase;

    protected $table = 'places';

    protected $guarded = [];

    public function parentPlace(): BelongsTo
    {
        return $this->belongsTo(static::caseModel('Place'), 'parent_id');
    }
}
