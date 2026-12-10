<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Tipi\ContentDimensions\Benchmarks\Http\Controllers\WineController;
use Tipi\ContentDimensions\Benchmarks\Http\Controllers\WineWriteController;

Route::middleware('auth')->group(static function (): void {
    Route::get('/wines', [WineController::class, 'index']);
    Route::get('/wines/deep', [WineController::class, 'deepPage']);
    Route::get('/wines/export', [WineController::class, 'export']);
    Route::get('/wines/{wine}', [WineController::class, 'show'])->whereNumber('wine');
    Route::get('/wines/{wine}/locales', [WineController::class, 'locales'])->whereNumber('wine');
    Route::get('/api/wines', [WineController::class, 'api']);
    Route::get('/reports/brands', [WineController::class, 'brandReport']);

    Route::post('/wines', [WineWriteController::class, 'store']);
    Route::post('/wines/import', [WineWriteController::class, 'import']);
    Route::put('/wines/{wine}', [WineWriteController::class, 'update'])->whereNumber('wine');
    Route::put('/wines/{wine}/content', [WineWriteController::class, 'updateContent'])->whereNumber('wine');
    Route::delete('/wines/{wine}', [WineWriteController::class, 'destroy'])->whereNumber('wine');
    Route::post('/wines/{id}/restore', [WineWriteController::class, 'restore'])->whereNumber('id');
    Route::delete('/wines/{id}/force', [WineWriteController::class, 'forceDestroy'])->whereNumber('id');
});
