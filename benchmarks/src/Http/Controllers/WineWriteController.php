<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Benchmarks\Http\Controllers;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Tipi\ContentDimensions\Benchmarks\Http\Queries;
use Tipi\ContentDimensions\Benchmarks\Measure\Probe;
use Tipi\ContentDimensions\Benchmarks\Models\Media;

/**
 * The editors' writes: create, edit, edit content across markets and
 * locales, delete, restore, import.
 */
final readonly class WineWriteController
{
    public function __construct(private Queries $queries) {}

    /**
     * A new wine with its content in several locales and markets, grapes
     * and media.
     */
    public function store(Request $request): JsonResponse
    {
        Gate::authorize('wines.create');

        $input = $request->validate($this->rules());

        $id = Probe::data(fn (): int => DB::transaction(fn (): int => $this->create($input, (int) $request->user()->getKey())));

        return new JsonResponse(['id' => $id], 201);
    }

    /**
     * 100 wines in one transaction.
     */
    public function import(Request $request): JsonResponse
    {
        Gate::authorize('wines.import');

        $input = $request->validate(['wines' => 'required|array|max:100', ...$this->rules('wines.*.')]);
        $user = (int) $request->user()->getKey();

        $ids = Probe::data(fn (): array => DB::transaction(fn (): array => array_map(fn (array $wine): int => $this->create($wine, $user), $input['wines'])));

        return new JsonResponse(['ids' => $ids], 201);
    }

    /**
     * The edit form of the current market and locale: some columns and
     * some dimensional attributes.
     */
    public function update(Request $request, Model $wine): JsonResponse
    {
        Gate::authorize('wines.update');

        $input = $request->validate([
            'title' => 'required|string|max:255',
            'status' => 'required|in:draft,published,archived',
            'name' => 'required|string|max:255',
            'short_description' => 'required|string',
            'bottle_volume' => 'required|integer',
            'bottle_name' => 'required|string|max:255',
        ]);

        Probe::data(function () use ($request, $wine, $input): void {
            $this->queries->writeCurrent($wine, [...$input, 'bottle_volume' => (int) $input['bottle_volume'], 'updated_by' => $request->user()->getKey()], (string) $request->attributes->get('market'), (string) $request->attributes->get('locale'));
            $wine->save();
        });

        return new JsonResponse(['id' => $wine->getKey()]);
    }

    /**
     * The translation and market editor: content in several locales and
     * markets at once.
     */
    public function updateContent(Request $request, Model $wine): JsonResponse
    {
        Gate::authorize('wines.translate');

        $input = $request->validate($this->contentRules());

        Probe::data(function () use ($request, $wine, $input): void {
            $this->queries->writeContent($wine, $input['content']);
            $wine->updated_by = $request->user()->getKey();
            $wine->save();
        });

        return new JsonResponse(['id' => $wine->getKey()]);
    }

    public function destroy(Request $request, Model $wine): JsonResponse
    {
        Gate::authorize('wines.delete');

        Probe::data(function () use ($request, $wine): void {
            $wine->deleted_by = $request->user()->getKey();
            $wine->save();
            $wine->delete();
        });

        return new JsonResponse(null, 204);
    }

    public function restore(int $id): JsonResponse
    {
        Gate::authorize('wines.restore');

        Probe::data(function () use ($id): void {
            $wine = $this->queries->wines()->onlyTrashed()->findOrFail($id);
            $wine->deleted_by = null;
            $wine->restore();
        });

        return new JsonResponse(['id' => $id]);
    }

    public function forceDestroy(int $id): JsonResponse
    {
        Gate::authorize('wines.force-delete');

        Probe::data(fn (): bool => (bool) $this->queries->wines()->withTrashed()->findOrFail($id)->forceDelete());

        return new JsonResponse(null, 204);
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function create(array $input, int $user): int
    {
        $wine = new ($this->queries->model('Wine'));
        $wine->fill([...$input['wine'], 'is_featured' => (bool) ($input['wine']['is_featured'] ?? false), 'created_by' => $user, 'updated_by' => $user]);
        $this->queries->writeContent($wine, $input['content']);
        $wine->save();

        $wine->grapeVarieties()->attach(collect($input['grapes'])->mapWithKeys(static fn (array $grape): array => [$grape['id'] => ['percentage' => $grape['percentage']]])->all());

        foreach ($input['media'] as $order => $item) {
            $media = Media::query()->create([...$item, 'disk' => 's3', 'size' => (int) $item['size']]);
            $this->queries->media($wine)->attach($media->getKey(), ['collection' => $item['type'].'s', 'sort_order' => $order]);
        }

        return (int) $wine->getKey();
    }

    /**
     * @return array<string, string>
     */
    private function rules(string $prefix = ''): array
    {
        return [
            "{$prefix}wine" => 'required|array',
            "{$prefix}wine.title" => 'required|string|max:255',
            "{$prefix}wine.slug" => 'required|string|max:255',
            "{$prefix}wine.status" => 'required|in:draft,published,archived',
            "{$prefix}wine.colour" => 'required|string|max:255',
            "{$prefix}wine.sweetness" => 'required|string|max:255',
            "{$prefix}wine.wine_style" => 'required|string|max:255',
            "{$prefix}wine.vinification_method" => 'nullable|string|max:255',
            "{$prefix}wine.fermentation_method" => 'nullable|string|max:255',
            "{$prefix}wine.maturation_method" => 'nullable|string|max:255',
            "{$prefix}wine.maturation_vessel" => 'nullable|string|max:255',
            "{$prefix}wine.harvest_notes" => 'nullable|string',
            "{$prefix}wine.vintage" => 'required|integer|min:1900|max:2100',
            "{$prefix}wine.abv_min" => 'required|integer',
            "{$prefix}wine.abv_max" => 'required|integer',
            "{$prefix}wine.serving_temperature_min" => 'required|integer',
            "{$prefix}wine.serving_temperature_max" => 'required|integer',
            "{$prefix}wine.sort_order" => 'required|integer',
            "{$prefix}wine.is_featured" => 'boolean',
            "{$prefix}wine.brand_id" => 'required|integer',
            "{$prefix}wine.region_id" => 'required|integer',
            "{$prefix}wine.region_of_appellation_id" => 'required|integer',
            ...$this->contentRules($prefix),
            "{$prefix}grapes" => 'required|array',
            "{$prefix}grapes.*.id" => 'required|integer',
            "{$prefix}grapes.*.percentage" => 'required|numeric|between:0,100',
            "{$prefix}media" => 'array',
            "{$prefix}media.*.type" => 'required|in:image,video,file',
            "{$prefix}media.*.path" => 'required|string|max:255',
            "{$prefix}media.*.mime_type" => 'required|string|max:64',
            "{$prefix}media.*.size" => 'required|integer',
        ];
    }

    /**
     * @return array<string, string>
     */
    private function contentRules(string $prefix = ''): array
    {
        return [
            "{$prefix}content" => 'required|array',
            "{$prefix}content.locale" => 'required|array',
            "{$prefix}content.locale.*.name" => 'required|string|max:255',
            "{$prefix}content.locale.*.*" => 'nullable|string',
            "{$prefix}content.market" => 'array',
            "{$prefix}content.market.*.*" => 'nullable|integer',
            "{$prefix}content.bottle" => 'array',
            "{$prefix}content.bottle.*.*.*" => 'nullable|string|max:255',
        ];
    }
}
