<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\MissingAttributeException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Tipi\ContentDimensions\Exceptions\MalformedDimensionalValuesException;
use Tipi\ContentDimensions\Tests\Fixtures\Models\JsonWine;
use Tipi\ContentDimensions\Tests\TestCase;

beforeEach(function (): void {
    useMarket('germany');
    useLocale('de');
});

afterEach(function (): void {
    Model::preventAccessingMissingAttributes(false);
});

/**
 * The decoded JSON columns of a wine.
 *
 * @return array<string, mixed>
 */
function jsonColumns(JsonWine $wine): array
{
    $row = (array) DB::table('json_wines')->where('id', $wine->getKey())->first(['name', 'bottle_name', 'volume', 'bottle']);

    return array_map(fn (?string $json): mixed => $json === null ? null : json_decode($json, true), $row);
}

it('stores each attribute as a JSON object keyed by coordinate', function (): void {
    $wine = wine([
        'locale:en' => ['name' => 'Saperavi'],
        'locale:de' => ['name' => 'Saperawi'],
        'locale:de|market:germany' => ['bottle_name' => 'Saperawi DE'],
        'market:europe' => ['volume' => 700, 'bottle' => ['shape' => 'burgundy']],
    ], class: JsonWine::class);

    expect(jsonColumns($wine))->toBe([
        'name' => ['locale:de' => 'Saperawi', 'locale:en' => 'Saperavi'],
        'bottle_name' => ['locale:de|market:germany' => 'Saperawi DE'],
        'volume' => ['market:europe' => 700],
        'bottle' => ['market:europe' => ['shape' => 'burgundy']],
    ]);
});

it('sorts coordinates, so equal values are stored as equal JSON', function (): void {
    $wine = new JsonWine;
    $wine->at(market: 'usa')->volume = 750;
    $wine->at(market: 'eu')->volume = 700;
    $wine->save();

    // MySQL and PostgreSQL store JSON in a normalized form of their own.
    expect(DB::table('json_wines')->value('volume'))->toBe(match (TestCase::databaseDriver()) {
        'sqlite' => '{"market:eu":700,"market:usa":750}',
        'mysql' => '{"market:eu": 700, "market:usa": 750}',
        'pgsql' => '{"market:eu": 700, "market:usa": 750}',
    });
});

it('stores NULL for an attribute without values', function (): void {
    $wine = reload(wine(['market:germany' => ['volume' => 750]], class: JsonWine::class));

    $wine->at(market: 'germany')->volume = null;
    $wine->save();

    expect(DB::table('json_wines')->value('volume'))->toBeNull();
});

it('reads without queries', function (): void {
    $wine = reload(wine(['locale:de' => ['name' => 'Saperawi'], 'market:europe' => ['volume' => 700]], class: JsonWine::class));

    expect(countQueries(fn () => [$wine->name, $wine->volume, $wine->at(market: 'usa')->volume, $wine->getDimensionalValues(), $wine->toArray()]))->toBe(0);
});

it('rejects malformed columns', function (string $json): void {
    $wine = wine(class: JsonWine::class);
    DB::table('json_wines')->update(['volume' => $json]);

    reload($wine)->volume;
})->throws(MalformedDimensionalValuesException::class, 'The stored values of [volume] of ['.JsonWine::class.'] are malformed')->with([
    'a list' => ['[750]'],
    'a number' => ['750'],
    'a string' => ['"750"'],
]);

it('leaves out of toArray() what a select() left out', function (): void {
    wine(['locale:de' => ['name' => 'Saperawi'], 'market:europe' => ['volume' => 700]], class: JsonWine::class);

    $array = JsonWine::select('id', 'name')->first()->toArray();

    expect($array)->toHaveKey('name', 'Saperawi')
        ->and($array)->not->toHaveKey('volume');
});

it('reports a column a select() left out when missing attributes are prevented', function (): void {
    wine(['market:europe' => ['volume' => 700]], class: JsonWine::class);
    Model::preventAccessingMissingAttributes();

    JsonWine::select('id')->first()->volume;
})->throws(MissingAttributeException::class);

it('fails to save values of a model deleted meanwhile', function (): void {
    $wine = reload(wine(['market:europe' => ['volume' => 700]], class: JsonWine::class));
    DB::table('json_wines')->delete();

    $wine->at(market: 'eu')->volume = 750;
    $wine->save();
})->throws(ModelNotFoundException::class);

it('compares by the stored JSON type', function (): void {
    $number = wine(['market:germany' => ['volume' => 9]], class: JsonWine::class);
    $text = wine(['market:germany' => ['volume' => 'nine']], class: JsonWine::class);
    $numeric = wine(['market:germany' => ['volume' => '10']], class: JsonWine::class);

    expect(JsonWine::whereDimensional('volume', '<', 10)->pluck('id')->all())->toEqual([$number->getKey()])
        ->and(JsonWine::whereDimensional('volume', '=', 'nine')->pluck('id')->all())->toEqual([$text->getKey()])
        ->and(JsonWine::whereDimensional('volume', '=', '10')->pluck('id')->all())->toEqual([$numeric->getKey()])
        // Numbers sort numerically before text.
        ->and(JsonWine::orderByDimensional('volume')->pluckDimensional('volume')->values()->all())->toBe([9, '10', 'nine']);
});
