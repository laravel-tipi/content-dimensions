<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Benchmarks\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * The wine of every case; the cases differ in where the dimensional
 * attributes live.
 */
abstract class Wine extends Model
{
    use RelatesWithinCase;
    use SoftDeletes;

    protected $table = 'wines';

    protected $guarded = [];

    public function brand(): BelongsTo
    {
        return $this->belongsTo(static::caseModel('Brand'));
    }

    public function grapeVarieties(): BelongsToMany
    {
        return $this->belongsToMany(static::caseModel('GrapeVariety'), 'grape_variety_wine', 'wine_id', 'grape_variety_id')
            ->withPivot('percentage');
    }

    public function region(): BelongsTo
    {
        return $this->belongsTo(static::caseModel('Place'), 'region_id');
    }

    public function regionOfAppellation(): BelongsTo
    {
        return $this->belongsTo(static::caseModel('Place'), 'region_of_appellation_id');
    }

    public function media(): BelongsToMany
    {
        return $this->belongsToMany(Media::class, 'media_wine', 'wine_id', 'media_id')
            ->withPivot('collection', 'sort_order')
            ->orderByPivot('sort_order');
    }

    public function images(): BelongsToMany
    {
        return $this->media()->wherePivot('collection', 'images');
    }

    public function videos(): BelongsToMany
    {
        return $this->media()->wherePivot('collection', 'videos');
    }

    public function files(): BelongsToMany
    {
        return $this->media()->wherePivot('collection', 'files');
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public function publishedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'published_by');
    }

    public function approvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function archivedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'archived_by');
    }

    public function deletedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'deleted_by');
    }

    protected function casts(): array
    {
        return [
            'abv_min' => 'integer',
            'abv_max' => 'integer',
            'serving_temperature_min' => 'integer',
            'serving_temperature_max' => 'integer',
            'vintage' => 'integer',
            'sort_order' => 'integer',
            'is_featured' => 'boolean',
            'published_at' => 'datetime',
            'archived_at' => 'datetime',
            'approved_at' => 'datetime',
        ];
    }
}
