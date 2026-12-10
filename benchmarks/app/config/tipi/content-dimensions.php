<?php

declare(strict_types=1);

use Tipi\ContentDimensions\Benchmarks\BenchCase;
use Tipi\ContentDimensions\Benchmarks\Dimensions\LocaleDimension;
use Tipi\ContentDimensions\Benchmarks\Dimensions\MarketDimension;

return [
    'dimensions' => [MarketDimension::class, LocaleDimension::class],

    // Every market in the current locale before another locale.
    'fallback_order' => ['market', 'locale'],

    // The variants case serves the contexts the benchmark reads in (A, B, C).
    'variants' => ($case = BenchCase::tryFrom((string) env('BENCH_CASE')))?->hasVariants() ? [
        'models' => array_map($case->model(...), ['Wine', 'Brand', 'GrapeVariety', 'Place']),
        'served' => ['market' => ['default', 'germany', 'austria'], 'locale' => ['en', 'de', 'de-AT', 'fr']],
    ] : [],
];
