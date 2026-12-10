<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Benchmarks\Http;

use Illuminate\Database\Eloquent\Model;
use Tipi\ContentDimensions\Benchmarks\WineAttributes;

/**
 * What the pages show of a wine: every value is read as a template would
 * read it ($wine->name, $wine->brand->name).
 */
final class WinePresenter
{
    /**
     * A row of a listing.
     *
     * @return array<string, mixed>
     */
    public static function summary(Model $wine): array
    {
        $region = $wine->region;

        return [
            'id' => $wine->id,
            'slug' => $wine->slug,
            'title' => $wine->title,
            'name' => $wine->name,
            'short_description' => $wine->short_description,
            'colour' => $wine->colour,
            'vintage' => $wine->vintage,
            'bottle_volume' => $wine->bottle_volume,
            'bottle_name' => $wine->bottle_name,
            'brand' => $wine->brand?->name,
            'grapes' => $wine->grapeVarieties->map(static fn (Model $grape): string => $grape->name.' '.$grape->pivot->percentage.'%')->all(),
            'region' => $region?->name,
            'country' => $region?->parentPlace?->name,
            'image' => $wine->images->first()?->path,
        ];
    }

    /**
     * A wine's page: every attribute and relation.
     *
     * @return array<string, mixed>
     */
    public static function detail(Model $wine): array
    {
        $data = ['id' => $wine->id];

        foreach ([...WineAttributes::STRINGS, ...WineAttributes::TEXTS, ...WineAttributes::INTEGERS] as $attribute) {
            $data[$attribute] = $wine->getAttribute($attribute);
        }

        foreach (['is_featured', 'published_at', 'approved_at', 'archived_at', 'created_at', 'updated_at'] as $attribute) {
            $value = $wine->getAttribute($attribute);
            $data[$attribute] = $value instanceof \DateTimeInterface ? $value->format(DATE_ATOM) : $value;
        }

        $place = static fn (?Model $place): ?array => $place === null ? null : ['name' => $place->name, 'parent' => $place->parentPlace?->name];
        $media = static fn (iterable $media): array => collect($media)->map(static fn (Model $item): array => ['path' => $item->path, 'type' => $item->type, 'size' => $item->size])->all();

        return [
            ...$data,
            'brand' => $wine->brand?->name,
            'grapes' => $wine->grapeVarieties->map(static fn (Model $grape): array => ['name' => $grape->name, 'percentage' => $grape->pivot->percentage])->all(),
            'region' => $place($wine->region),
            'appellation' => $place($wine->regionOfAppellation),
            'images' => $media($wine->images),
            'videos' => $media($wine->videos),
            'files' => $media($wine->files),
            'created_by' => $wine->createdBy?->name,
            'updated_by' => $wine->updatedBy?->name,
            'published_by' => $wine->publishedBy?->name,
            'approved_by' => $wine->approvedBy?->name,
            'archived_by' => $wine->archivedBy?->name,
            'deleted_by' => $wine->deletedBy?->name,
        ];
    }

    /**
     * A row of the export.
     *
     * @return list<mixed>
     */
    public static function exportRow(Model $wine): array
    {
        $row = [$wine->id];

        foreach ([...WineAttributes::STRINGS, ...WineAttributes::TEXTS, ...WineAttributes::INTEGERS] as $attribute) {
            $row[] = $wine->getAttribute($attribute);
        }

        $row[] = $wine->brand?->name;
        $row[] = $wine->region?->name;

        return $row;
    }
}
