<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Validator;
use Tipi\ContentDimensions\Rules\DimensionalValues;
use Tipi\ContentDimensions\Tests\Fixtures\Models\Wine;

/**
 * @return list<string>
 */
function validationErrors(mixed $values): array
{
    return Validator::make(['values' => $values], ['values' => [new DimensionalValues(Wine::class)]])->errors()->get('values');
}

it('accepts what fillDimensionalValues() accepts', function (): void {
    expect(validationErrors([
        'locale:de' => ['name' => 'Saperawi'],
        'locale:de|market:germany' => ['bottle_name' => 'Saperawi DE', 'back_label' => null],
        'market:eu' => ['volume' => 700],
    ]))->toBe([]);
});

it('works with wildcard rules for the values', function (): void {
    $validator = Validator::make(
        ['values' => ['market:eu' => ['volume' => 'a lot']]],
        ['values' => [new DimensionalValues(Wine::class)], 'values.*.volume' => ['nullable', 'integer']],
    );

    expect($validator->errors()->keys())->toBe(['values.market:eu.volume']);
});

it('rejects malformed payloads', function (mixed $values, string $message): void {
    expect(validationErrors($values))->toBe([$message]);
})->with([
    'not an array' => ['nope', 'The values field must be a list of values keyed by coordinate.'],
    'malformed key' => [['market' => ['volume' => 1]], 'The values field contains an invalid coordinate [market].'],
    'unsorted key' => [['market:eu|locale:de' => ['bottle_name' => 'x']], 'The values field contains an invalid coordinate [market:eu|locale:de].'],
    'unknown value' => [['market:mars' => ['volume' => 1]], 'The values field contains an invalid coordinate [market:mars].'],
    'unknown dimension' => [['channel:web' => ['volume' => 1]], 'The values field contains an invalid coordinate [channel:web].'],
    'values not an array' => [['market:eu' => 700], 'The values field must contain a list of values for coordinate [market:eu].'],
    'plain attribute' => [['locale:de' => ['abv' => 1]], 'The values field contains an attribute [abv] that does not vary by any dimension.'],
    'wrong dimensions' => [['locale:de' => ['bottle_name' => 'x']], 'The values field cannot store [bottle_name] at coordinate [locale:de].'],
]);

it('reports every problem', function (): void {
    expect(validationErrors([
        'market:mars' => ['volume' => 1],
        'locale:de' => ['abv' => 1, 'volume' => 1],
    ]))->toHaveCount(3);
});
