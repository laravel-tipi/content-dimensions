<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Tests\Fixtures\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Tipi\ContentDimensions\Contracts\DimensionalModel;
use Tipi\ContentDimensions\Relations\DimensionalBelongsTo;
use Tipi\ContentDimensions\Relations\DimensionalBelongsToMany;
use Tipi\ContentDimensions\Relations\DimensionalHasMany;
use Tipi\ContentDimensions\Relations\DimensionalHasManyThrough;
use Tipi\ContentDimensions\Relations\DimensionalHasOne;
use Tipi\ContentDimensions\Relations\DimensionalHasOneThrough;
use Tipi\ContentDimensions\Relations\DimensionalMorphMany;
use Tipi\ContentDimensions\Relations\DimensionalMorphOne;
use Tipi\ContentDimensions\Relations\DimensionalMorphTo;
use Tipi\ContentDimensions\Relations\DimensionalMorphToMany;
use Tipi\ContentDimensions\Tests\Fixtures\Attributes\Marketable;
use Tipi\ContentDimensions\Tests\Fixtures\Attributes\Translatable;

/**
 * The declarations every storage's wine shares. abv: plain column;
 * name: locale; volume, bottle: market; bottle_name, back_label: market
 * and locale; importer_id: market (the key of importer());
 * sponsor_type, sponsor_id: market (the morph columns of sponsor()).
 *
 * Market-dimensional relations: media (through {table}_media; images and
 * videos are its collections; with empty markers), prices (hasMany),
 * label (hasOne), notes (morphMany), featuredNote (morphOne), tags
 * (morphToMany); importer (belongsTo, by importer_id), sponsor (morphTo);
 * bottlings (through batches, the coordinate on bottlings), batchBottlings
 * (the coordinate on batches), firstBottling (hasOneThrough). awards: a
 * plain relation.
 */
#[Translatable(['name', 'bottle_name', 'back_label'])]
#[Marketable(['bottle_name', 'back_label', 'volume', 'bottle', 'importer_id', 'sponsor_type', 'sponsor_id', 'media', 'prices', 'label', 'notes', 'featuredNote', 'tags', 'bottlings', 'batchBottlings', 'firstBottling'])]
abstract class BaseWine extends Model implements DimensionalModel
{
    protected $guarded = [];

    public function media(): DimensionalBelongsToMany
    {
        return $this->dimensionalBelongsToMany(Media::class, $this->getTable().'_media', 'wine_id', 'media_id')
            ->withPivot('collection', 'position')
            ->orderByPivot('position')
            ->withEmptyMarkers();
    }

    public function images(): DimensionalBelongsToMany
    {
        return $this->media()->wherePivot('collection', 'images');
    }

    public function videos(): DimensionalBelongsToMany
    {
        return $this->media()->wherePivot('collection', 'videos');
    }

    public function importer(): DimensionalBelongsTo
    {
        return $this->dimensionalBelongsTo(Importer::class);
    }

    public function prices(): DimensionalHasMany
    {
        return $this->dimensionalHasMany(Price::class, 'wine_id')->orderBy('amount');
    }

    public function label(): DimensionalHasOne
    {
        return $this->dimensionalHasOne(Label::class, 'wine_id');
    }

    public function notes(): DimensionalMorphMany
    {
        return $this->dimensionalMorphMany(Note::class, 'noteable')->orderBy('body');
    }

    public function featuredNote(): DimensionalMorphOne
    {
        return $this->dimensionalMorphOne(Note::class, 'noteable');
    }

    public function tags(): DimensionalMorphToMany
    {
        return $this->dimensionalMorphToMany(Tag::class, 'taggable')->orderBy('name');
    }

    public function sponsor(): DimensionalMorphTo
    {
        return $this->dimensionalMorphTo();
    }

    public function bottlings(): DimensionalHasManyThrough
    {
        return $this->dimensionalHasManyThrough(Bottling::class, Batch::class, 'wine_id', 'batch_id')->orderBy('label');
    }

    public function batchBottlings(): DimensionalHasManyThrough
    {
        return $this->dimensionalHasManyThrough(Bottling::class, Batch::class, 'wine_id', 'batch_id', coordinateOn: 'through')->orderBy('label');
    }

    public function firstBottling(): DimensionalHasOneThrough
    {
        return $this->dimensionalHasOneThrough(Bottling::class, Batch::class, 'wine_id', 'batch_id')->orderBy('label');
    }

    public function awards(): BelongsToMany
    {
        return $this->belongsToMany(Media::class, $this->getTable().'_media', 'wine_id', 'media_id')->wherePivot('collection', 'awards');
    }
}
