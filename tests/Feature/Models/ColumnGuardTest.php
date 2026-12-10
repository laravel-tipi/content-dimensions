<?php

declare(strict_types=1);

use Tipi\ContentDimensions\Exceptions\DimensionalColumnQueryException;
use Tipi\ContentDimensions\Support\DimensionalColumnGuard;

beforeEach(function (): void {
    useMarket('germany');
    useLocale('de');
});

it('rejects dimensional attributes used as columns', function (string $class, string $clause): void {
    $table = (new $class)->getTable();

    $query = match ($clause) {
        'where' => $class::where('volume', 750),
        'qualified' => $class::where("{$table}.volume", 750),
        'whereIn' => $class::whereIn('volume', [750]),
        'whereNull' => $class::whereNull('volume'),
        'whereColumn' => $class::whereColumn('abv', 'volume'),
        'nested' => $class::where(fn ($query) => $query->where('abv', 1)->orWhere('volume', 750)),
        'orderBy' => $class::orderBy('volume'),
    };

    expect(fn () => $query->get())->toThrow(DimensionalColumnQueryException::class, "Attribute [volume] of [{$class}] varies by dimension and is not a column");
})->with('storages')->with(['where', 'qualified', 'whereIn', 'whereNull', 'whereColumn', 'nested', 'orderBy']);

it('catches the firstOrCreate trap', function (string $class): void {
    $class::firstOrCreate(['volume' => 750]);
})->with('storages')->throws(DimensionalColumnQueryException::class);

it('leaves columns, JSON paths and other tables alone', function (string $class): void {
    wine(['market:germany' => ['volume' => 750]], ['abv' => 13.5], $class);

    expect($class::where('abv', 13.5)->orderBy('id')->count())->toBe(1)
        ->and($class::where('other_table.volume', 1)->toRawSql())->toContain('other_table')
        ->and($class::where('bottle->shape', 'x')->toRawSql())->toContain('bottle');
})->with('storages');

it('can be skipped', function (string $class): void {
    expect($class::withoutGlobalScope(DimensionalColumnGuard::class)->where('volume', 750)->toRawSql())->toContain('volume');
})->with('storages');
