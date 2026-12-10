<?php

declare(strict_types=1);

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Tipi\ContentDimensions\Benchmarks\BenchServiceProvider;
use Tipi\ContentDimensions\Benchmarks\Http\Middleware\ApplyContext;
use Tipi\ContentDimensions\Benchmarks\Http\Middleware\LoadAppState;
use Tipi\ContentDimensions\ContentDimensionsServiceProvider;
use Tipi\DbSchema\DbSchemaServiceProvider;

/*
 | The benchmark application: a Laravel 13 application as `laravel new`
 | creates it, with the catalog's routes. With the package (BENCH_CASE
 | table, json or shared), its providers are registered as package
 | discovery would register them; the baseline does not have the package.
 */

$providers = [BenchServiceProvider::class];

if ((getenv('BENCH_CASE') ?: 'baseline') !== 'baseline') {
    array_unshift($providers, DbSchemaServiceProvider::class, ContentDimensionsServiceProvider::class);
}

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(web: __DIR__.'/../routes/web.php')
    ->withProviders($providers, withBootstrapProviders: false)
    ->withMiddleware(static function (Middleware $middleware): void {
        $middleware->web(append: [ApplyContext::class, LoadAppState::class]);
    })
    ->withExceptions(static function (Exceptions $exceptions): void {})
    ->create();
