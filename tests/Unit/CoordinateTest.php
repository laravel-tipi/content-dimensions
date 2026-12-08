<?php

declare(strict_types=1);

use Tipi\ContentDimensions\Coordinate;
use Tipi\ContentDimensions\Exceptions\InvalidCoordinateException;

it('sorts dimensions by key, whatever the given order', function (): void {
    $a = Coordinate::of(['market' => 'germany', 'locale' => 'de']);
    $b = Coordinate::of(['locale' => 'de', 'market' => 'germany']);

    expect($a->key())->toBe('locale:de|market:germany')
        ->and($b->key())->toBe('locale:de|market:germany')
        ->and($a->equals($b))->toBeTrue()
        ->and($a->dimensions())->toBe(['locale', 'market'])
        ->and($a->values())->toBe(['locale' => 'de', 'market' => 'germany'])
        ->and((string) $a)->toBe('locale:de|market:germany');
});

it('keys single-dimension and empty coordinates', function (): void {
    expect(Coordinate::of(['locale' => 'de'])->key())->toBe('locale:de')
        ->and(Coordinate::empty()->key())->toBe('')
        ->and(Coordinate::empty()->isEmpty())->toBeTrue()
        ->and(Coordinate::of([])->equals(Coordinate::empty()))->toBeTrue();
});

it('accepts common value formats', function (string $value): void {
    expect(Coordinate::of(['locale' => $value])->get('locale'))->toBe($value);
})->with(['pt-BR', 'zh_Hant', 'v1.2', '01JF7Y3W8Z9QH2K4N6P8R0T2V4', '42']);

it('rejects invalid dimension keys', function (mixed $key): void {
    Coordinate::of([$key => 'de']);
})->throws(InvalidCoordinateException::class, 'Invalid dimension key')->with([
    'uppercase' => 'Locale',
    'leading digit' => '1locale',
    'separator' => 'loc:ale',
    'numeric' => 0,
]);

it('rejects invalid values', function (mixed $value): void {
    Coordinate::of(['locale' => $value]);
})->throws(InvalidCoordinateException::class, 'Invalid value')->with([
    'empty' => '',
    'pipe' => 'a|b',
    'colon' => 'a:b',
    'space' => 'a b',
    'not a string' => 5,
    'null' => null,
]);

it('parses its own keys', function (array $values): void {
    $coordinate = Coordinate::of($values);

    expect(Coordinate::fromKey($coordinate->key())->equals($coordinate))->toBeTrue();
})->with([
    'two dimensions' => [['market' => 'germany', 'locale' => 'de']],
    'one dimension' => [['market' => 'eu']],
    'empty' => [[]],
]);

it('rejects malformed keys', function (string $key, string $message): void {
    expect(fn () => Coordinate::fromKey($key))->toThrow(InvalidCoordinateException::class, $message);
})->with([
    'not sorted' => ['market:germany|locale:de', 'dimensions must be sorted by key'],
    'missing value' => ['locale', 'is not a dimension:value pair'],
    'extra colon' => ['locale:de:x', 'is not a dimension:value pair'],
    'repeated dimension' => ['locale:de|locale:en', 'appears twice'],
    'empty pair' => ['locale:de|', 'is not a dimension:value pair'],
    'invalid value' => ['locale:', 'Invalid value'],
]);

it('is immutable', function (): void {
    $coordinate = Coordinate::of(['market' => 'germany', 'locale' => 'de']);

    $changed = $coordinate->with('market', 'eu');

    expect($coordinate->key())->toBe('locale:de|market:germany')
        ->and($changed->key())->toBe('locale:de|market:eu')
        ->and($coordinate->with('channel', 'web')->key())->toBe('channel:web|locale:de|market:germany')
        ->and($coordinate->without('market')->key())->toBe('locale:de')
        ->and($coordinate->only(['market', 'channel'])->key())->toBe('market:germany');
});

it('reads values', function (): void {
    $coordinate = Coordinate::of(['market' => 'germany']);

    expect($coordinate->has('market'))->toBeTrue()
        ->and($coordinate->has('locale'))->toBeFalse()
        ->and($coordinate->get('market'))->toBe('germany')
        ->and(fn () => $coordinate->get('locale'))
        ->toThrow(InvalidCoordinateException::class, 'Coordinate [market:germany] has no value for dimension [locale]');
});

it('validates values added with with()', function (): void {
    Coordinate::empty()->with('market', 'a|b');
})->throws(InvalidCoordinateException::class);
