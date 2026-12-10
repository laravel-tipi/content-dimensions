<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Benchmarks;

use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Tipi\ContentDimensions\Benchmarks\Dimensions\LocaleDimension;
use Tipi\ContentDimensions\Benchmarks\Dimensions\MarketDimension;
use Tipi\ContentDimensions\Benchmarks\Http\Queries;
use Tipi\ContentDimensions\Benchmarks\Measure\Probe;
use Tipi\ContentDimensions\Benchmarks\Models\User;

/**
 * The benchmark application's own provider: permissions, the case's
 * models, the dimensions (with the package), and the probe's query timer.
 */
final class BenchServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $case = BenchCase::from((string) config('bench.case'));

        $this->app->singleton(Queries::class, static fn (): Queries => new Queries($case));

        if ($case->isDimensional()) {
            $this->app->singleton(MarketDimension::class);
            $this->app->singleton(LocaleDimension::class);
        }
    }

    public function boot(Queries $queries): void
    {
        DB::listen(static function (QueryExecuted $query): void {
            Probe::query($query->time);
        });

        Gate::before(static fn (User $user, string $ability): ?bool => $user->hasPermission($ability) ? true : null);

        $wine = $queries->model('Wine');

        Route::bind('wine', static fn (string $id) => $queries->withValues($wine::query())->findOrFail((int) $id));

        if ($queries->case === BenchCase::Shared) {
            Relation::enforceMorphMap([
                'wine' => $wine,
                'brand' => $queries->model('Brand'),
                'grape_variety' => $queries->model('GrapeVariety'),
                'place' => $queries->model('Place'),
            ]);
        }
    }
}
