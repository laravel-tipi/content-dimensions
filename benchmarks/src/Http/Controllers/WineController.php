<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Benchmarks\Http\Controllers;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Tipi\ContentDimensions\Benchmarks\Http\Queries;
use Tipi\ContentDimensions\Benchmarks\Http\WinePresenter;
use Tipi\ContentDimensions\Benchmarks\Measure\Probe;
use Tipi\ContentDimensions\DimensionRegistry;

/**
 * The catalog's pages: listings of 100 wines, a wine's page, the API, a
 * report and an export.
 */
final readonly class WineController
{
    public function __construct(private Queries $queries) {}

    /**
     * A page of 100 wines. variant: flat (filter and sort by columns),
     * dimensional (by dimensional attributes), search (text search),
     * complex (filters across relations). eager=1 loads what the rows show
     * with the wines; otherwise every row loads it lazily.
     */
    public function index(Request $request): JsonResponse
    {
        Gate::authorize('wines.view');

        $variant = (string) $request->query('variant', 'flat');
        $eager = $request->boolean('eager');
        $page = max(1, (int) $request->query('page', 1));
        $country = (int) $request->query('country', 1);

        $data = Probe::data(function () use ($variant, $eager, $page, $country): array {
            $query = $this->queries->wines();

            match ($variant) {
                'flat' => $query
                    ->where('status', 'published')
                    ->where('is_featured', false)
                    ->whereBetween('vintage', [2000, 2020])
                    ->orderByDesc('published_at'),
                'dimensional' => $this->queries->orderBy(
                    $this->queries->where($query, 'bottle_volume', '=', 750),
                    'name',
                ),
                'search' => $query->where(fn (Builder $query): Builder => $this->queries->where(
                    $this->queries->where($query, 'name', 'like', '%Golden Fox%'),
                    'short_description', 'like', '%velvety tannins%', 'or',
                )),
                'complex' => $this->queries->orderBy(
                    $this->queries->where($query, 'bottle_volume', '=', 750)
                        ->where('status', 'published')
                        ->whereBetween('vintage', [2005, 2020])
                        ->whereHas('grapeVarieties', fn (Builder $grapes): Builder => $this->queries->where($grapes, 'name', 'like', 'Silver%'))
                        ->whereHas('region', static fn (Builder $region): Builder => $region->where('parent_id', $country))
                        ->whereHas('images'),
                    'name',
                ),
            };

            $query->orderBy('id');

            if ($eager) {
                $this->queries->withValues($query->with($this->queries->listRelations()));
            }

            $wines = $query->paginate(100, page: $page);

            return [
                'total' => $wines->total(),
                'data' => $wines->getCollection()->map(WinePresenter::summary(...))->all(),
            ];
        });

        return new JsonResponse($data);
    }

    /**
     * A page far into the catalog, sorted by name: offset ?offset.
     */
    public function deepPage(Request $request): JsonResponse
    {
        Gate::authorize('wines.view');

        $offset = (int) $request->query('offset', 0);

        $data = Probe::data(function () use ($offset): array {
            $query = $this->queries->orderBy($this->queries->wines(), 'name')->orderBy('id')->offset($offset)->limit(100);
            $this->queries->withValues($query->with($this->queries->listRelations()));

            return $query->get()->map(WinePresenter::summary(...))->all();
        });

        return new JsonResponse($data);
    }

    /**
     * A wine's page, with every relation.
     */
    public function show(Model $wine): JsonResponse
    {
        Gate::authorize('wines.view');

        $data = Probe::data(function () use ($wine): array {
            $wine->load($this->queries->detailRelations());

            return WinePresenter::detail($wine);
        });

        return new JsonResponse($data);
    }

    /**
     * A wine shown in three locales (a language switcher's previews).
     */
    public function locales(Model $wine): JsonResponse
    {
        Gate::authorize('wines.view');

        $data = Probe::data(function () use ($wine): array {
            $wine->load($this->queries->listRelations());
            $pages = [];

            foreach (['en', 'de', 'fr'] as $locale) {
                $pages[$locale] = $this->queries->dimensional
                    ? app(DimensionRegistry::class)->within(['locale' => $locale], static fn (): array => WinePresenter::summary($wine))
                    : WinePresenter::summary($wine);
            }

            return $pages;
        });

        return new JsonResponse($data);
    }

    /**
     * The API: 100 wines with their relations, serialized by Eloquent.
     */
    public function api(Request $request): JsonResponse
    {
        Gate::authorize('wines.view');

        $page = max(1, (int) $request->query('page', 1));

        $data = Probe::data(function () use ($page): array {
            $query = $this->queries->wines()->where('status', 'published')->orderBy('id');
            $this->queries->withValues($query->with($this->queries->listRelations()));

            return $query->simplePaginate(100, page: $page)->getCollection()->toArray();
        });

        return new JsonResponse($data);
    }

    /**
     * The 20 brands with the most 750 ml wines.
     */
    public function brandReport(): JsonResponse
    {
        Gate::authorize('reports.view');

        $data = Probe::data(function (): array {
            $counts = $this->queries->where($this->queries->wines(), 'bottle_volume', '=', 750)
                ->select('brand_id')
                ->selectRaw('count(*) as wines')
                ->groupBy('brand_id')
                ->orderByDesc('wines')
                ->orderBy('brand_id')
                ->limit(20)
                ->toBase()
                ->get();

            $brands = $this->queries->withValues($this->queries->model('Brand')::query())
                ->whereKey($counts->pluck('brand_id')->all())
                ->get()
                ->keyBy('id');

            return $counts->map(static fn (object $row): array => ['brand' => $brands[$row->brand_id]?->name, 'wines' => (int) $row->wines])->all();
        });

        return new JsonResponse($data);
    }

    /**
     * A CSV export of ?wines wines, in chunks of 1,000.
     */
    public function export(Request $request): JsonResponse
    {
        Gate::authorize('wines.export');

        $limit = (int) $request->query('wines', 10_000);

        $bytes = Probe::data(function () use ($limit): int {
            $file = fopen('php://temp', 'w+b');

            $query = $this->queries->wines()->where('id', '<=', $limit)->with([
                'brand' => fn ($query) => $this->queries->withValues($query),
                'region' => fn ($query) => $this->queries->withValues($query),
            ]);

            $this->queries->withValues($query)->chunkById(1000, static function ($wines) use ($file): void {
                foreach ($wines as $wine) {
                    fputcsv($file, WinePresenter::exportRow($wine), escape: '');
                }
            });

            $bytes = (int) ftell($file);
            fclose($file);

            return $bytes;
        });

        return new JsonResponse(['bytes' => $bytes]);
    }
}
