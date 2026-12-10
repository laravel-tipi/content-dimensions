<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Benchmarks\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;
use Tipi\ContentDimensions\Benchmarks\Models\Setting;

/**
 * The application's settings, through the cache, as most applications
 * load some state on every request.
 */
final class LoadAppState
{
    public function handle(Request $request, Closure $next): Response
    {
        $settings = Cache::remember('app-state', 3600, static fn (): array => Setting::query()->pluck('value', 'key')->all());

        app()->instance('settings', $settings);

        return $next($request);
    }
}
