<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Benchmarks\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Tipi\ContentDimensions\Benchmarks\Catalog;
use Tipi\ContentDimensions\Benchmarks\Dimensions\LocaleDimension;
use Tipi\ContentDimensions\Benchmarks\Dimensions\MarketDimension;
use Tipi\ContentDimensions\Benchmarks\Http\Queries;

/**
 * The visitor's market and locale (?market=, ?locale=): the application's
 * locale, and with the package the dimensions' current values.
 */
final readonly class ApplyContext
{
    public function __construct(private Queries $queries) {}

    public function handle(Request $request, Closure $next): Response
    {
        $market = (string) $request->query('market', 'default');
        $locale = (string) $request->query('locale', 'en');

        abort_unless(array_key_exists($market, Catalog::PARENTS) && in_array($locale, Catalog::locales(), true), 404);

        $request->attributes->set('market', $market);
        $request->attributes->set('locale', $locale);
        app()->setLocale($locale);

        if ($this->queries->dimensional) {
            app(MarketDimension::class)->current = $market;
            app(LocaleDimension::class)->current = $locale;
        }

        return $next($request);
    }
}
