<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tipi\ContentDimensions\Exceptions\InvalidDimensionalModelException;
use Tipi\ContentDimensions\Exceptions\MalformedDimensionalValuesException;
use Tipi\ContentDimensions\Models\DimensionalValue;
use Tipi\ContentDimensions\Schemas\IntegerKeyDimensionalValueSchema;
use Tipi\ContentDimensions\Schemas\StringKeyDimensionalValueSchema;
use Tipi\ContentDimensions\Schemas\UuidKeyDimensionalValueSchema;
use Tipi\ContentDimensions\Tests\Fixtures\Models\ElsewhereDimensionalValue;
use Tipi\ContentDimensions\Tests\Fixtures\Models\SharedWine;
use Tipi\ContentDimensions\Tests\Fixtures\Models\SoftSharedWine;
use Tipi\ContentDimensions\Tests\Fixtures\Models\UlidSharedWine;
use Tipi\ContentDimensions\Tests\Fixtures\Models\UuidSharedWine;
use Tipi\ContentDimensions\Tests\TestCase;
use Tipi\DbSchema\SchemaRegistry;

beforeEach(function (): void {
    useMarket('germany');
    useLocale('de');
});

afterEach(function (): void {
    Relation::morphMap([], false);
});

/**
 * The shared rows: [owner_type, owner_id, attribute, coordinate, decoded value].
 *
 * @return list<array{0: string, 1: string, 2: string, 3: string, 4: mixed}>
 */
function sharedRows(): array
{
    return DB::table('dimensional_values')->orderBy('owner_type')->orderBy('owner_id')->orderBy('coordinate')->orderBy('attribute')->get()
        ->map(fn (object $row): array => [$row->owner_type, (string) $row->owner_id, $row->attribute, $row->coordinate, json_decode($row->value, true)])
        ->all();
}

it('stores one row per model, attribute and coordinate', function (): void {
    $wine = wine([
        'locale:de' => ['name' => 'Saperawi'],
        'locale:de|market:germany' => ['bottle_name' => 'Saperawi DE', 'back_label' => 'Trocken'],
        'market:europe' => ['volume' => 700, 'bottle' => ['shape' => 'burgundy']],
    ], class: SharedWine::class);
    $id = (string) $wine->getKey();

    expect(sharedRows())->toBe([
        [SharedWine::class, $id, 'name', 'locale:de', 'Saperawi'],
        [SharedWine::class, $id, 'back_label', 'locale:de|market:germany', 'Trocken'],
        [SharedWine::class, $id, 'bottle_name', 'locale:de|market:germany', 'Saperawi DE'],
        [SharedWine::class, $id, 'bottle', 'market:europe', ['shape' => 'burgundy']],
        [SharedWine::class, $id, 'volume', 'market:europe', 700],
    ]);
});

it('deletes the row of a value set to null', function (): void {
    $wine = reload(wine(['market:europe' => ['volume' => 700, 'bottle' => ['shape' => 'burgundy']]], class: SharedWine::class));

    $wine->at(market: 'europe')->volume = null;
    $wine->save();

    expect(array_column(sharedRows(), 2))->toBe(['bottle']);
});

it('keeps the values of other model types apart', function (): void {
    $wine = wine(['market:europe' => ['volume' => 700]], class: SharedWine::class);
    $soft = wine(['market:europe' => ['volume' => 750]], class: SoftSharedWine::class);

    expect((string) $wine->getKey())->toBe((string) $soft->getKey())
        ->and(reload($wine)->volume)->toBe(700)
        ->and(reload($soft)->volume)->toBe(750)
        ->and(SharedWine::whereDimensional('volume', '=', 750)->count())->toBe(0);

    $wine->delete();

    expect(reload($soft)->volume)->toBe(750);
});

it('stores the morph alias of a mapped model', function (): void {
    Relation::morphMap(['shared-wine' => SharedWine::class]);

    $wine = wine(['market:europe' => ['volume' => 700]], class: SharedWine::class);

    expect(sharedRows()[0][0])->toBe('shared-wine')
        ->and(reload($wine)->volume)->toBe(700)
        ->and(SharedWine::whereDimensional('volume', '=', 700)->count())->toBe(1);
});

it('ignores rows of attributes no longer declared', function (): void {
    $wine = wine(['market:europe' => ['volume' => 700]], class: SharedWine::class);
    DB::table('dimensional_values')->insert(['owner_type' => SharedWine::class, 'owner_id' => $wine->getKey(), 'attribute' => 'vintage', 'coordinate' => 'market:europe', 'value' => '2019']);

    expect(stored($wine))->toBe(['market:europe' => ['volume' => 700]]);
});

it('rejects malformed rows', function (): void {
    $wine = wine(class: SharedWine::class);
    $row = ['owner_type' => SharedWine::class, 'owner_id' => $wine->getKey(), 'attribute' => 'volume', 'coordinate' => 'market:germany', 'value' => '{not json'];

    // Only SQLite stores invalid JSON in a JSON column.
    if (TestCase::databaseDriver() !== 'sqlite') {
        expect(fn () => DB::table('dimensional_values')->insert($row))->toThrow(QueryException::class);

        return;
    }

    DB::table('dimensional_values')->insert($row);

    expect(fn () => reload($wine)->volume)->toThrow(MalformedDimensionalValuesException::class, 'The stored values of [volume] of ['.SharedWine::class.'] are malformed');
});

it('requires the shared model on the model connection', function (): void {
    $this->configureDimensions(['shared.model' => ElsewhereDimensionalValue::class]);

    $wine = new SharedWine;
    $wine->name = 'Saperawi';
    $wine->save();
})->throws(InvalidDimensionalModelException::class, 'its dimensional value rows (['.ElsewhereDimensionalValue::class.']) are on [secondary]');

it('stores the values of models with other key types', function (string $keyType, string $class): void {
    $this->recreateSharedTable(['polymorphic.key_type' => $keyType]);

    $wine = wine(['market:europe' => ['volume' => 700], 'locale:de' => ['name' => 'Saperawi']], class: $class);

    expect(stored($wine))->toBe(['locale:de' => ['name' => 'Saperawi'], 'market:europe' => ['volume' => 700]])
        ->and($class::whereDimensional('volume', '=', 700)->pluck('id')->all())->toBe([$wine->getKey()])
        ->and($class::with('dimensionalValues')->first()->volume)->toBe(700)
        ->and($class::pluckDimensional('name')->all())->toBe([$wine->getKey() => 'Saperawi']);

    $wine->delete();

    expect(DB::table('dimensional_values')->count())->toBe(0);
})->with([
    'uuid' => ['uuid', UuidSharedWine::class],
    'ulid' => ['ulid', UlidSharedWine::class],
    'string, integer keys' => ['string', SharedWine::class],
    'string, uuid keys' => ['string', UuidSharedWine::class],
]);

it('mixes key types in a string owner_id column', function (): void {
    $this->recreateSharedTable(['polymorphic.key_type' => 'string']);

    $integer = wine(['market:europe' => ['volume' => 700]], class: SharedWine::class);
    $uuid = wine(['market:europe' => ['volume' => 750]], class: UuidSharedWine::class);

    expect(reload($integer)->volume)->toBe(700)
        ->and(reload($uuid)->volume)->toBe(750)
        ->and(SharedWine::whereDimensional('volume', '>', 600)->count())->toBe(1)
        ->and(UuidSharedWine::whereDimensional('volume', '>', 600)->count())->toBe(1);
});

it('rejects models whose keys do not fit the owner_id column', function (string $keyType, string $class, string $message): void {
    $this->configureDimensions(['polymorphic.key_type' => $keyType]);

    expect(fn () => (new $class)->dimensionalValues())->toThrow(InvalidDimensionalModelException::class, $message);
})->with([
    'uuid keys in an int column' => ['int', UuidSharedWine::class, 'its [string] keys do not fit the [int] owner_id column'],
    'int keys in a uuid column' => ['uuid', SharedWine::class, 'its [int] keys do not fit the [uuid] owner_id column'],
]);

it('rejects key values that do not fit the owner_id column', function (): void {
    $this->configureDimensions(['polymorphic.key_type' => 'uuid']);

    (new UuidSharedWine)->forceFill(['id' => 'not-a-uuid'])->dimensionalValues();
})->throws(InvalidDimensionalModelException::class, 'the key [not-a-uuid] does not fit the [uuid] owner_id column');

/*
 | The table
 */

it('declares the table for the configured key type', function (?string $keyType, string $schema): void {
    $this->configureDimensions(['shared.register_schema' => true, 'polymorphic.key_type' => $keyType]);

    expect(app(SchemaRegistry::class)->classes())->toContain($schema);
})->with([
    'int' => ['int', IntegerKeyDimensionalValueSchema::class],
    'uuid' => ['uuid', UuidKeyDimensionalValueSchema::class],
    'string' => ['string', StringKeyDimensionalValueSchema::class],
    'Laravel\'s default' => [null, IntegerKeyDimensionalValueSchema::class],
]);

it('declares no table unless asked to', function (): void {
    expect(app(SchemaRegistry::class)->classes())->toBe([]);
});

it('creates the declared table with schema:generate', function (): void {
    expect(Schema::getColumnListing('dimensional_values'))->toEqualCanonicalizing(['id', 'owner_type', 'owner_id', 'attribute', 'coordinate', 'value', 'created_at', 'updated_at'])
        ->and(collect(Schema::getIndexes('dimensional_values'))->firstWhere('name', 'tipi_dimensional_values_owner_unique'))
        ->toMatchArray(['columns' => ['owner_type', 'owner_id', 'attribute', 'coordinate'], 'unique' => true]);
});

it('reads across models with the shared model', function (): void {
    wine(['market:europe' => ['volume' => 700]], class: SharedWine::class);
    wine(['market:europe' => ['volume' => 750]], class: SoftSharedWine::class);

    expect(DimensionalValue::query()->orderBy('owner_type')->get()->map(fn (DimensionalValue $row): array => [$row->owner_type, $row->value])->all())
        ->toBe([[SharedWine::class, 700], [SoftSharedWine::class, 750]])
        ->and(DimensionalValue::query()->first()->owner)->toBeInstanceOf(SharedWine::class);
});
