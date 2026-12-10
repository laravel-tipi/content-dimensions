<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Benchmarks\Http;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\Relation;
use Tipi\ContentDimensions\Benchmarks\BenchCase;
use Tipi\ContentDimensions\Benchmarks\WineAttributes;
use Tipi\ContentDimensions\Contracts\DimensionalModel;

/**
 * What the application's code does differently with the package: filter,
 * sort, eager load and write dimensional attributes through it. The
 * baseline does the same with plain columns, as an application without
 * the package would.
 */
final readonly class Queries
{
    public bool $dimensional;

    public function __construct(public BenchCase $case)
    {
        $this->dimensional = $case->isDimensional();
    }

    /**
     * @return class-string<Model>
     */
    public function model(string $name): string
    {
        return $this->case->model($name);
    }

    public function wines(): Builder
    {
        return $this->model('Wine')::query();
    }

    /**
     * Load the values the current context's reads need with the models.
     */
    public function withValues(Builder|Relation $query): Builder|Relation
    {
        // Variants load the stored values they point to themselves.
        return $this->dimensional && ! $this->case->hasVariants() ? $query->withDimensionalValues() : $query;
    }

    public function where(Builder|Relation $query, string $attribute, string $operator, mixed $value, string $boolean = 'and'): Builder|Relation
    {
        if ($this->dimensional && ($attribute === 'name' || WineAttributes::isDimensional($attribute))) {
            return $boolean === 'or'
                ? $query->orWhereDimensional($attribute, $operator, $value)
                : $query->whereDimensional($attribute, $operator, $value);
        }

        return $query->where($attribute, $operator, $value, $boolean);
    }

    public function orderBy(Builder $query, string $attribute, string $direction = 'asc'): Builder
    {
        if ($this->dimensional && WineAttributes::isDimensional($attribute)) {
            return $query->orderByDimensional($attribute, $direction);
        }

        return $query->orderBy($attribute, $direction);
    }

    /**
     * What a listing shows of each wine's relations.
     *
     * @return array<array-key, mixed>
     */
    public function listRelations(): array
    {
        if (! $this->dimensional) {
            return ['brand', 'grapeVarieties', 'region.parentPlace', 'images'];
        }

        $values = fn (Relation $query): Relation => $this->withValues($query);

        return [
            'brand' => $values,
            'grapeVarieties' => $values,
            'region' => fn (Relation $query): Relation => $this->withValues($query)->with(['parentPlace' => $values]),
            'images',
        ];
    }

    /**
     * Everything a wine's page shows.
     *
     * @return array<array-key, mixed>
     */
    public function detailRelations(): array
    {
        $users = ['createdBy', 'updatedBy', 'publishedBy', 'approvedBy', 'archivedBy', 'deletedBy'];

        if (! $this->dimensional) {
            return ['brand', 'grapeVarieties', 'region.parentPlace', 'regionOfAppellation.parentPlace', 'images', 'videos', 'files', ...$users];
        }

        $values = fn (Relation $query): Relation => $this->withValues($query);
        $place = fn (Relation $query): Relation => $this->withValues($query)->with(['parentPlace' => $values]);

        return [
            'brand' => $values,
            'grapeVarieties' => $values,
            'region' => $place,
            'regionOfAppellation' => $place,
            'images', 'videos', 'files',
            ...$users,
        ];
    }

    /**
     * Write content posted for coordinates: locale => attributes, market =>
     * attributes, market => locale => attributes. The baseline has one
     * value per attribute: it stores the (default, en) ones.
     *
     * @param  array{locale?: array<string, array<string, mixed>>, market?: array<string, array<string, mixed>>, bottle?: array<string, array<string, array<string, mixed>>>}  $content
     */
    public function writeContent(Model $wine, array $content): void
    {
        if (! $wine instanceof DimensionalModel) {
            $wine->fill([
                ...$content['locale']['en'] ?? [],
                ...$content['market']['default'] ?? [],
                ...$content['bottle']['default']['en'] ?? [],
            ]);

            return;
        }

        $values = [];

        foreach ($content['locale'] ?? [] as $locale => $attributes) {
            $values["locale:{$locale}"] = $attributes;
        }

        foreach ($content['market'] ?? [] as $market => $attributes) {
            $values["market:{$market}"] = array_map(intval(...), $attributes);
        }

        foreach ($content['bottle'] ?? [] as $market => $locales) {
            foreach ($locales as $locale => $attributes) {
                $values["locale:{$locale}|market:{$market}"] = $attributes;
            }
        }

        $wine->fillDimensionalValues($values);
    }

    /**
     * The wine's media to attach new media to: with the package, the
     * default market's.
     */
    public function media(Model $wine): BelongsToMany
    {
        return $this->dimensional ? $wine->media()->at(['market' => 'default']) : $wine->media();
    }

    /**
     * Write attributes at the current context (what an edit form of the
     * current market and locale posts).
     *
     * @param  array<string, mixed>  $attributes
     */
    public function writeCurrent(Model $wine, array $attributes, string $market, string $locale): void
    {
        foreach ($attributes as $attribute => $value) {
            if ($wine instanceof DimensionalModel && WineAttributes::isDimensional($attribute)) {
                $wine->setDimensionalValue($attribute, ['market' => $market, 'locale' => $locale], $value);
            } else {
                $wine->setAttribute($attribute, $value);
            }
        }
    }
}
