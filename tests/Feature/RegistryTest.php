<?php

declare(strict_types=1);

use Tipi\ContentDimensions\Contracts\ListsValues;
use Tipi\ContentDimensions\Exceptions\DimensionNotFoundException;
use Tipi\ContentDimensions\Exceptions\InvalidCoordinateException;
use Tipi\ContentDimensions\Exceptions\InvalidDimensionException;
use Tipi\ContentDimensions\Facades\Dimensions;
use Tipi\ContentDimensions\Tests\Fixtures\Dimensions\CallbackDimension;
use Tipi\ContentDimensions\Tests\Fixtures\Dimensions\LocaleDimension;
use Tipi\ContentDimensions\Tests\Fixtures\Dimensions\MarketDimension;

it('reads the current coordinate from the dimensions', function (): void {
    expect(dimensions()->current()->key())->toBe('locale:en|market:default');

    useMarket('germany');
    useLocale('de');

    expect(dimensions()->current()->key())->toBe('locale:de|market:germany')
        ->and(dimensions()->current(['locale'])->key())->toBe('locale:de')
        ->and(dimensions()->currentValue('market'))->toBe('germany');
});

it('rejects an invalid current value', function (): void {
    dimensions()->register(new CallbackDimension('channel', current: 'a|b'));

    dimensions()->current();
})->throws(InvalidDimensionException::class, 'Dimension [channel] returned the invalid current value [a|b]');

it('reports unknown dimensions', function (): void {
    dimensions()->get('channel');
})->throws(DimensionNotFoundException::class, 'Dimension [channel] is not registered');

it('builds coordinates of registered dimensions', function (): void {
    expect(dimensions()->coordinate(['locale' => 'de', 'market' => 'germany'])->key())->toBe('locale:de|market:germany')
        ->and(dimensions()->has('market'))->toBeTrue()
        ->and(dimensions()->has('channel'))->toBeFalse();
});

it('checks values with dimensions that validate them', function (): void {
    dimensions()->coordinate(['market' => 'mars']);
})->throws(InvalidCoordinateException::class, 'Dimension [market] has no value [mars]');

it('accepts any well-formed value for dimensions that do not validate them', function (): void {
    expect(dimensions()->coordinate(['locale' => 'xx'])->key())->toBe('locale:xx');
});

it('rejects coordinates of unknown dimensions', function (): void {
    dimensions()->coordinate(['channel' => 'web']);
})->throws(DimensionNotFoundException::class);

it('builds chains from the dimensions', function (): void {
    expect(dimensions()->chain('market', 'germany'))->toBe(['germany', 'eu', 'europe', 'default'])
        ->and(dimensions()->chain('market', 'russia'))->toBe(['russia', 'default'])
        ->and(dimensions()->chain('market', 'default'))->toBe(['default'])
        ->and(dimensions()->chain('locale', 'ka'))->toBe(['ka', 'en']);
});

it('rejects broken fallback chains', function (array $fallbacks, string $message): void {
    dimensions()->register(new CallbackDimension('channel', fallbacks: static fn (): array => $fallbacks));

    expect(fn () => dimensions()->chain('channel', 'a'))
        ->toThrow(InvalidDimensionException::class, "Dimension [channel] returned invalid fallbacks for [a]: {$message}");
})->with([
    'contains itself' => [['b', 'a'], 'the chain contains the value itself'],
    'duplicate' => [['b', 'c', 'b'], 'the chain contains a value twice'],
    'invalid value' => [['b|c'], 'every value must be a string'],
    'not a string' => [[1], 'every value must be a string'],
    'not a list' => [['x' => 'b'], 'expected a list'],
]);

it('runs a callback within values, delegating to each dimension', function (): void {
    useMarket('usa');

    $seen = dimensions()->within(['locale' => 'de', 'market' => 'germany'], fn (): string => dimensions()->current()->key());

    expect($seen)->toBe('locale:de|market:germany')
        ->and(dimensions()->current()->key())->toBe('locale:en|market:usa');
});

it('scopes only the given dimensions', function (): void {
    useLocale('ka');

    expect(dimensions()->within(['market' => 'eu'], fn (): string => dimensions()->current()->key()))
        ->toBe('locale:ka|market:eu');
});

it('restores the values when the callback throws', function (): void {
    try {
        dimensions()->within(['market' => 'germany', 'locale' => 'de'], fn () => throw new RuntimeException('boom'));
    } catch (RuntimeException) {
    }

    expect(app(MarketDimension::class)->current)->toBe('default')
        ->and(app(LocaleDimension::class)->current)->toBe('en');
});

it('validates values before scoping', function (): void {
    $ran = false;

    expect(fn () => dimensions()->within(['market' => 'mars'], function () use (&$ran): void {
        $ran = true;
    }))->toThrow(InvalidCoordinateException::class);

    expect($ran)->toBeFalse();
});

it('is available through the facade', function (): void {
    expect(Dimensions::within(['market' => 'eu'], fn (): string => Dimensions::currentValue('market')))->toBe('eu')
        ->and(Dimensions::keys())->toBe(['market', 'locale']);
});

it('lists the values of dimensions that can list them', function (): void {
    $market = dimensions()->get('market');
    assert($market instanceof ListsValues);

    expect($market->label())->toBe('Market')
        ->and(dimensions()->values('market'))->toBe([
            'default' => 'All markets',
            'europe' => 'Europe',
            'eu' => 'European Union',
            'germany' => 'Germany',
            'russia' => 'Russia',
            'usa' => 'United States',
        ])
        ->and(Dimensions::values('market'))->toBe(dimensions()->values('market'))
        // The locale fixture doesn't implement ListsValues.
        ->and(dimensions()->values('locale'))->toBeNull()
        ->and(fn () => dimensions()->values('channel'))->toThrow(DimensionNotFoundException::class);
});
