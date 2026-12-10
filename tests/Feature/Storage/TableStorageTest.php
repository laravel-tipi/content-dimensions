<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Tipi\ContentDimensions\Exceptions\InvalidDimensionalModelException;
use Tipi\ContentDimensions\Tests\Fixtures\Models\ElsewhereWine;
use Tipi\ContentDimensions\Tests\Fixtures\Models\OrphanWine;
use Tipi\ContentDimensions\Tests\Fixtures\Models\Wine;

beforeEach(function (): void {
    useMarket('germany');
    useLocale('de');
});

it('keeps one row per coordinate, each with the attributes of its dimensions', function (): void {
    wine([
        'locale:de' => ['name' => 'Saperawi'],
        'locale:de|market:germany' => ['bottle_name' => 'Saperawi DE', 'back_label' => 'Trocken'],
        'market:germany' => ['volume' => 750, 'bottle' => ['shape' => 'burgundy']],
    ]);

    expect(rows())->toBe([
        'locale:de' => ['name' => 'Saperawi'],
        'locale:de|market:germany' => ['bottle_name' => 'Saperawi DE', 'back_label' => 'Trocken'],
        'market:germany' => ['volume' => 750, 'bottle' => ['shape' => 'burgundy']],
    ]);
});

it('deletes rows left without values', function (): void {
    $wine = reload(wine(['locale:de|market:germany' => ['bottle_name' => 'Saperawi', 'back_label' => 'Trocken'], 'market:germany' => ['volume' => 750]]));

    $wine->at(market: 'germany')->bottle_name = null;
    $wine->at(market: 'germany')->volume = null;
    $wine->save();

    expect(rows())->toBe(['locale:de|market:germany' => ['back_label' => 'Trocken']]);
});

it('writes and reads through the row model casts', function (): void {
    $wine = wine(['market:germany' => ['volume' => '750', 'bottle' => ['shape' => 'burgundy']]]);

    expect(DB::table('wine_dimensional_values')->value('bottle'))->toBeString()
        ->and(reload($wine)->volume)->toBe(750)
        ->and(reload($wine)->bottle)->toBe(['shape' => 'burgundy']);
});

it('compares like the table columns', function (): void {
    $wine = wine(['market:germany' => ['volume' => 9]]);
    wine(['market:germany' => ['volume' => 10]]);

    expect(Wine::whereDimensional('volume', '<', 10)->pluck('id')->all())->toEqual([$wine->getKey()])
        ->and(Wine::orderByDimensional('volume', 'desc')->pluckDimensional('volume')->values()->all())->toBe([10, 9]);
});

it('requires the row model', function (): void {
    (new OrphanWine)->dimensionalValues();
})->throws(InvalidDimensionalModelException::class, 'OrphanWineDimensionalValue] does not exist');

it('requires the rows on the model connection', function (): void {
    $wine = new ElsewhereWine;
    $wine->name = 'Saperawi';
    $wine->save();
})->throws(InvalidDimensionalModelException::class, 'is on the [testing] connection, but its dimensional value rows');
