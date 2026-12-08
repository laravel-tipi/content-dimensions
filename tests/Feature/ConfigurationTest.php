<?php

declare(strict_types=1);

use Tipi\ContentDimensions\Config\ContentDimensionsConfig;
use Tipi\ContentDimensions\DimensionRegistry;
use Tipi\ContentDimensions\Exceptions\InvalidContentDimensionsConfigurationException;
use Tipi\ContentDimensions\Exceptions\InvalidDimensionException;
use Tipi\ContentDimensions\Resolvers\NestedCandidateResolver;
use Tipi\ContentDimensions\Tests\Fixtures\Dimensions\CallbackDimension;
use Tipi\ContentDimensions\Tests\Fixtures\Dimensions\LocaleDimension;
use Tipi\ContentDimensions\Tests\Fixtures\Dimensions\MarketDimension;
use Tipi\ContentDimensions\Tests\Fixtures\Resolvers\ExactOnlyResolver;

it('ships defaults with no dimensions', function (): void {
    $config = ContentDimensionsConfig::fromArray(require __DIR__.'/../../config/tipi/content-dimensions.php');

    expect($config->dimensions)->toBe([])
        ->and($config->fallbackOrder)->toBeNull()
        ->and($config->resolver)->toBe(NestedCandidateResolver::class);
});

it('registers the configured dimensions in order', function (): void {
    expect(dimensions()->keys())->toBe(['market', 'locale'])
        ->and(dimensions()->get('market'))->toBe(app(MarketDimension::class))
        ->and(dimensions()->get('locale'))->toBe(app(LocaleDimension::class))
        ->and(dimensions()->fallbackOrder())->toBe(['market', 'locale'])
        ->and(dimensions()->defaultResolver())->toBe(NestedCandidateResolver::class);
});

it('falls back in registration order without a configured order', function (): void {
    $this->configureDimensions(['fallback_order' => null, 'dimensions' => [LocaleDimension::class, MarketDimension::class]]);

    expect(dimensions()->fallbackOrder())->toBe(['locale', 'market']);
});

it('requires the fallback order to list every registered dimension once', function (array $order): void {
    $this->configureDimensions(['fallback_order' => $order]);

    dimensions()->fallbackOrder();
})->throws(InvalidContentDimensionsConfigurationException::class, 'must list every registered dimension exactly once')->with([
    'missing' => [['market']],
    'unknown' => [['market', 'locale', 'channel']],
    'replaced' => [['market', 'channel']],
]);

it('rejects invalid configuration', function (string $key, mixed $value, string $message): void {
    $this->configureDimensions([$key => $value]);

    expect(fn () => app(DimensionRegistry::class))->toThrow(InvalidContentDimensionsConfigurationException::class, $message);
})->with([
    'unknown key' => ['shared', true, 'Unknown configuration key [tipi.content-dimensions.shared]'],
    'dimensions not a list' => ['dimensions', ['market' => MarketDimension::class], '[tipi.content-dimensions.dimensions]: expected a list'],
    'not a dimension' => ['dimensions', [stdClass::class], '[tipi.content-dimensions.dimensions.0]: expected a class implementing'],
    'duplicate dimension' => ['dimensions', [MarketDimension::class, MarketDimension::class], 'expected each class once'],
    'order not a list' => ['fallback_order', 'market', '[tipi.content-dimensions.fallback_order]: expected a non-empty list'],
    'empty order' => ['fallback_order', [], 'expected a non-empty list'],
    'invalid order key' => ['fallback_order', ['market', 'Locale'], '[tipi.content-dimensions.fallback_order.1]: expected a dimension key'],
    'duplicate order key' => ['fallback_order', ['market', 'market'], 'expected each dimension key once'],
    'invalid resolver' => ['resolver', stdClass::class, '[tipi.content-dimensions.resolver]: expected a class implementing'],
]);

it('rejects a configuration that is not an array', function (): void {
    config()->set('tipi.content-dimensions', 'nope');
    $this->configureDimensions([]);

    app(DimensionRegistry::class);
})->throws(InvalidContentDimensionsConfigurationException::class, '[tipi.content-dimensions]: expected an array');

it('uses the configured resolver by default', function (): void {
    $this->configureDimensions(['resolver' => ExactOnlyResolver::class]);

    expect(dimensions()->defaultResolver())->toBe(ExactOnlyResolver::class);
});

it('registers dimensions from other packages', function (): void {
    $this->configureDimensions(['fallback_order' => null]);
    $this->app->afterResolving(DimensionRegistry::class, static function (DimensionRegistry $registry): void {
        $registry->register(new CallbackDimension('channel'));
    });

    expect(dimensions()->keys())->toBe(['market', 'locale', 'channel'])
        ->and(dimensions()->fallbackOrder())->toBe(['market', 'locale', 'channel']);
});

it('rejects a second dimension with the same key', function (): void {
    dimensions()->register(new CallbackDimension('market'));
})->throws(InvalidDimensionException::class, 'A dimension with the key [market] is already registered');

it('rejects invalid dimension keys', function (): void {
    dimensions()->register(new CallbackDimension('Market'));
})->throws(InvalidDimensionException::class, 'has the invalid key [Market]');

it('rebuilds the registry for every scope', function (): void {
    $registry = dimensions();

    expect(dimensions())->toBe($registry);

    $this->app->forgetScopedInstances();

    expect(dimensions())->not->toBe($registry);
});
