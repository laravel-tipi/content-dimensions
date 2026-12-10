<?php

declare(strict_types=1);

use Tipi\ContentDimensions\Attributes\FallbackResolver;
use Tipi\ContentDimensions\Exceptions\AttributeNotDimensionalException;
use Tipi\ContentDimensions\Exceptions\DimensionNotFoundException;
use Tipi\ContentDimensions\Exceptions\InvalidCoordinateException;
use Tipi\ContentDimensions\Exceptions\InvalidDimensionalModelException;
use Tipi\ContentDimensions\Resolvers\NestedCandidateResolver;
use Tipi\ContentDimensions\Tests\Fixtures\Attributes\Marketable;
use Tipi\ContentDimensions\Tests\Fixtures\Models\LocaleFirstWine;
use Tipi\ContentDimensions\Tests\Fixtures\Models\OverriddenLocaleFirstWine;
use Tipi\ContentDimensions\Tests\Fixtures\Models\OverriddenWine;
use Tipi\ContentDimensions\Tests\Fixtures\Models\Wine;
use Tipi\ContentDimensions\Tests\Fixtures\Resolvers\BrokenResolver;
use Tipi\ContentDimensions\Tests\Fixtures\Resolvers\EmptyResolver;
use Tipi\ContentDimensions\Tests\Fixtures\Resolvers\ExactOnlyResolver;

const MARKET_FIRST = [
    'locale:de|market:germany',
    'locale:de|market:eu',
    'locale:de|market:europe',
    'locale:de|market:default',
    'locale:en|market:germany',
    'locale:en|market:eu',
    'locale:en|market:europe',
    'locale:en|market:default',
];

const LOCALE_FIRST = [
    'locale:de|market:germany',
    'locale:en|market:germany',
    'locale:de|market:eu',
    'locale:en|market:eu',
    'locale:de|market:europe',
    'locale:en|market:europe',
    'locale:de|market:default',
    'locale:en|market:default',
];

beforeEach(function (): void {
    useMarket('germany');
    useLocale('de');
});

it('tries every market before another locale when the market gives way first', function (): void {
    expect(keys(dimensions()->model(Wine::class)->candidates('bottle_name')))->toBe(MARKET_FIRST);
});

it('tries every locale before another market when the locale gives way first', function (): void {
    $this->configureDimensions(['fallback_order' => ['locale', 'market']]);

    expect(keys(dimensions()->model(Wine::class)->candidates('bottle_name')))->toBe(LOCALE_FIRST);
});

it('follows a class-level fallback order', function (): void {
    expect(keys(dimensions()->model(LocaleFirstWine::class)->candidates('bottle_name')))->toBe(LOCALE_FIRST)
        ->and(keys(dimensions()->model(LocaleFirstWine::class)->candidates('back_label')))->toBe(LOCALE_FIRST);
});

it('follows an attribute-level fallback order', function (): void {
    $wine = dimensions()->model(OverriddenWine::class);

    expect(keys($wine->candidates('back_label')))->toBe(LOCALE_FIRST)
        ->and(keys($wine->candidates('bottle_name')))->toBe(MARKET_FIRST)
        ->and($wine->dimensionsOf('back_label'))->toBe(['locale', 'market']);
});

it('prefers the attribute-level order over the class-level order', function (): void {
    $wine = dimensions()->model(OverriddenLocaleFirstWine::class);

    expect(keys($wine->candidates('bottle_name')))->toBe(MARKET_FIRST)
        ->and(keys($wine->candidates('back_label')))->toBe(LOCALE_FIRST);
});

it('follows an attribute-level resolver', function (): void {
    $wine = dimensions()->model(OverriddenWine::class);

    expect(keys($wine->candidates('bottle')))->toBe(['market:germany'])
        ->and($wine->resolverOf('bottle'))->toBe(ExactOnlyResolver::class)
        ->and($wine->resolverOf('volume'))->toBe(NestedCandidateResolver::class);
});

it('follows a class-level resolver', function (): void {
    $wine = dimensions()->model((new #[Marketable(['volume'])] #[FallbackResolver(ExactOnlyResolver::class)] class {})::class);

    expect(keys($wine->candidates('volume')))->toBe(['market:germany']);
});

it('follows the configured resolver', function (): void {
    $this->configureDimensions(['resolver' => ExactOnlyResolver::class]);
    useMarket('germany');
    useLocale('de');

    expect(keys(dimensions()->model(Wine::class)->candidates('bottle_name')))->toBe(['locale:de|market:germany']);
});

it('passes the chains to the resolver in fallback order', function (): void {
    expect(dimensions()->model(OverriddenWine::class)->chains('back_label'))->toBe([
        'locale' => ['de', 'en'],
        'market' => ['germany', 'eu', 'europe', 'default'],
    ]);
});

it('resolves attributes of a single dimension', function (): void {
    $wine = dimensions()->model(Wine::class);

    expect(keys($wine->candidates('name')))->toBe(['locale:de', 'locale:en'])
        ->and(keys($wine->candidates('volume')))->toBe(['market:germany', 'market:eu', 'market:europe', 'market:default']);

    useMarket('russia');
    useLocale('en');

    expect(keys($wine->candidates('volume')))->toBe(['market:russia', 'market:default'])
        ->and(keys($wine->candidates('name')))->toBe(['locale:en']);

    useMarket('default');

    expect(keys($wine->candidates('volume')))->toBe(['market:default']);
});

it('follows the current values', function (): void {
    useMarket('usa');
    useLocale('ka');

    expect(keys(dimensions()->model(Wine::class)->candidates('bottle_name')))->toBe([
        'locale:ka|market:usa',
        'locale:ka|market:default',
        'locale:en|market:usa',
        'locale:en|market:default',
    ]);
});

it('follows values scoped with within()', function (): void {
    $candidates = dimensions()->within(['market' => 'russia', 'locale' => 'en'], fn (): array => dimensions()->model(Wine::class)->candidates('bottle_name'));

    expect(keys($candidates))->toBe(['locale:en|market:russia', 'locale:en|market:default']);
});

it('resolves at given values, the current values filling the rest', function (): void {
    $wine = dimensions()->model(Wine::class);

    expect(keys($wine->candidates('bottle_name', ['market' => 'usa'])))->toBe([
        'locale:de|market:usa',
        'locale:de|market:default',
        'locale:en|market:usa',
        'locale:en|market:default',
    ])
        ->and($wine->coordinate('bottle_name', ['locale' => 'ka'])->key())->toBe('locale:ka|market:germany')
        ->and($wine->coordinate('bottle_name')->key())->toBe('locale:de|market:germany');
});

it('ignores given values of dimensions the attribute does not vary by', function (): void {
    $wine = dimensions()->model(Wine::class);

    expect(keys($wine->candidates('name', ['market' => 'usa'])))->toBe(['locale:de', 'locale:en'])
        ->and($wine->coordinate('volume', ['locale' => 'ka'])->key())->toBe('market:germany');
});

it('still validates given values the attribute does not vary by', function (array $at, string $exception): void {
    expect(fn () => dimensions()->model(Wine::class)->candidates('name', $at))->toThrow($exception);
})->with([
    'unknown value' => [['market' => 'mars'], InvalidCoordinateException::class],
    'unknown dimension' => [['channel' => 'web'], DimensionNotFoundException::class],
    'malformed value' => [['locale' => 'a|b'], InvalidCoordinateException::class],
]);

it('rejects plain attributes', function (): void {
    dimensions()->model(Wine::class)->candidates('abv');
})->throws(AttributeNotDimensionalException::class);

it('is deterministic', function (): void {
    $wine = dimensions()->model(Wine::class);

    expect(keys($wine->candidates('bottle_name')))->toBe(keys($wine->candidates('bottle_name')));
});

it('rejects resolvers that do not return coordinates', function (): void {
    dimensions()->model((new #[Marketable(['volume'])] #[FallbackResolver(BrokenResolver::class)] class {})::class)->candidates('volume');
})->throws(InvalidDimensionalModelException::class, 'must return a non-empty list of coordinates');

it('rejects resolvers that return no candidates', function (): void {
    dimensions()->model((new #[Marketable(['volume'])] #[FallbackResolver(EmptyResolver::class)] class {})::class)->candidates('volume');
})->throws(InvalidDimensionalModelException::class, 'must return a non-empty list of coordinates');
