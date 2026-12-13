<?php

declare(strict_types=1);

use Tipi\ContentDimensions\Exceptions\DimensionNotFoundException;
use Tipi\ContentDimensions\Exceptions\MissingDimensionalValueException;
use Tipi\ContentDimensions\Tests\Fixtures\Models\BaseWine;
use Tipi\ContentDimensions\Tests\Fixtures\Models\VariantJsonWine;
use Tipi\ContentDimensions\Tests\Fixtures\Models\VariantSharedWine;
use Tipi\ContentDimensions\Tests\Fixtures\Models\VariantWine;

/*
 | fallback: ['market'] falls back across the listed dimensions only: the
 | others keep their value, as if they had no fallbacks. English in
 | Germany, falling back across markets but never to another language.
 */

beforeEach(function (): void {
    useMarket('germany');
    useLocale('de');
});

/**
 * A bottle name in English for every market and in English for the EU,
 * and a German one for the default market only.
 */
function partialFallbackWine(string $class): BaseWine
{
    return reload(wine([
        'locale:en|market:default' => ['bottle_name' => 'Saperavi'],
        'locale:en|market:eu' => ['bottle_name' => 'Saperavi EU'],
        'locale:de|market:default' => ['bottle_name' => 'Saperawi'],
        'locale:en' => ['name' => 'Saperavi'],
    ], class: $class));
}

it('falls back across the listed dimensions only', function (string $class): void {
    $wine = partialFallbackWine($class);

    expect($wine->getDimensionalValue('bottle_name', ['locale' => 'en'], fallback: ['market']))->toBe('Saperavi EU')
        ->and($wine->getDimensionalValue('bottle_name', ['locale' => 'en', 'market' => 'russia'], fallback: ['market']))->toBe('Saperavi')
        // German in Germany: across markets to the default market's German.
        ->and($wine->getDimensionalValue('bottle_name', fallback: ['market']))->toBe('Saperawi')
        // Across locales only: Germany has nothing in English.
        ->and($wine->getDimensionalValue('bottle_name', ['locale' => 'ka'], fallback: ['locale']))->toBeNull()
        ->and($wine->getDimensionalValue('bottle_name', ['locale' => 'ka', 'market' => 'eu'], fallback: ['locale']))->toBe('Saperavi EU');
})->with('storages');

it('never falls back to another value of the dimensions left out', function (string $class): void {
    $wine = partialFallbackWine($class);

    // Georgian has nothing in any market; full fallback would give English.
    expect($wine->getDimensionalValue('bottle_name', ['locale' => 'ka'], fallback: ['market']))->toBeNull()
        ->and($wine->getDimensionalValue('bottle_name', ['locale' => 'ka'], fallback: true))->toBe('Saperavi EU');
})->with('storages');

it('reads like full fallback when the list names every dimension, and exactly when it names none', function (string $class): void {
    $wine = partialFallbackWine($class);

    expect($wine->getDimensionalValue('bottle_name', ['locale' => 'ka'], fallback: ['locale', 'market']))->toBe('Saperavi EU')
        ->and($wine->getDimensionalValue('bottle_name', ['locale' => 'ka'], fallback: []))->toBeNull()
        ->and($wine->getModelDimensions()->fallbackOf('bottle_name', ['market', 'locale']))->toBeTrue()
        ->and($wine->getModelDimensions()->fallbackOf('bottle_name', []))->toBeFalse()
        ->and($wine->getModelDimensions()->fallbackOf('bottle_name', ['market']))->toBe(['market']);
})->with('storages');

it('ignores dimensions the attribute does not vary by', function (string $class): void {
    $wine = partialFallbackWine($class);

    // name varies by locale alone: ['market'] leaves it nothing to fall back across.
    expect($wine->getDimensionalValue('name', fallback: ['market']))->toBeNull()
        ->and($wine->getDimensionalValue('name', fallback: ['market', 'locale']))->toBe('Saperavi')
        ->and($wine->getModelDimensions()->fallbackOf('name', ['market']))->toBeFalse();
})->with('storages');

it('rejects dimensions that are not registered', function (string $class): void {
    $wine = partialFallbackWine($class);

    expect(fn () => $wine->getDimensionalValue('bottle_name', fallback: ['markte']))->toThrow(DimensionNotFoundException::class, 'Dimension [markte] is not registered.')
        ->and(fn () => $class::whereDimensional('bottle_name', '=', 'x', fallback: ['markte'])->count())->toThrow(DimensionNotFoundException::class);
})->with('storages');

it('resolves where a value came from', function (string $class): void {
    $wine = partialFallbackWine($class);

    $inherited = $wine->resolveDimensionalValue('bottle_name', ['locale' => 'en'], fallback: ['market']);
    $missing = $wine->at(locale: 'ka')->resolve('bottle_name', fallback: ['market']);

    expect($inherited->isFallback())->toBeTrue()
        ->and($inherited->source?->key())->toBe('locale:en|market:eu')
        ->and($inherited->value)->toBe('Saperavi EU')
        ->and($missing->isMissing())->toBeTrue()
        ->and($wine->at(locale: 'en')->get('bottle_name', fallback: ['market']))->toBe('Saperavi EU')
        ->and($wine->resolveDimensionalValue('bottle_name', fallback: false)->isMissing())->toBeTrue();
})->with('storages');

it('fails on missing values, naming the dimensions that fell back', function (string $class): void {
    $wine = partialFallbackWine($class);

    expect($wine->getDimensionalValueOrFail('bottle_name', ['locale' => 'en'], fallback: ['market']))->toBe('Saperavi EU')
        ->and(fn () => $wine->getDimensionalValueOrFail('bottle_name', ['locale' => 'ka'], fallback: ['market']))
        ->toThrow(MissingDimensionalValueException::class, 'at [locale:ka|market:germany] or any of its fallbacks across [market].');

    try {
        $wine->getDimensionalValueOrFail('bottle_name', ['locale' => 'ka'], fallback: ['market']);
    } catch (MissingDimensionalValueException $exception) {
        expect($exception->fallback)->toBe(['market']);
    }
})->with('storages');

it('queries what a read shows', function (string $class): void {
    $wine = partialFallbackWine($class);
    $other = wine(['locale:en|market:default' => ['bottle_name' => 'Kisi']], class: $class);

    foreach ([['locale' => 'en'], ['locale' => 'ka'], ['locale' => 'de'], ['locale' => 'en', 'market' => 'russia']] as $at) {
        foreach ([$wine, reload($other)] as $model) {
            $value = $model->getDimensionalValue('bottle_name', $at, fallback: ['market']);
            $query = $class::query()->whereKey($model->getKey());

            expect((clone $query)->whereDimensional('bottle_name', '=', $value, $at, fallback: ['market'])->exists())->toBeTrue()
                ->and((clone $query)->pluckDimensional('bottle_name', at: $at, fallback: ['market'])->first())->toBe($value);
        }
    }

    expect($class::whereDimensionalIn('bottle_name', ['Saperavi EU', 'Kisi'], ['locale' => 'en'], fallback: ['market'])->count())->toBe(2)
        ->and($class::whereDimensional('bottle_name', '=', 'Saperavi EU', ['locale' => 'ka'], fallback: ['market'])->count())->toBe(0)
        ->and($class::orderByDimensional('bottle_name', 'desc', ['locale' => 'en'], fallback: ['market'])->pluck('id')->map(fn ($id): int => (int) $id)->all())
        ->toBe([(int) $wine->getKey(), (int) $other->getKey()])
        ->and($class::query()->selectDimensional('bottle_name', 'label', ['locale' => 'en'], fallback: ['market'])->orderBy('id')->get()->pluck('label')->all())
        ->toBe(['Saperavi EU', 'Kisi']);
})->with('storages');

describe('with variants', function (): void {
    beforeEach(function (): void {
        $this->useVariants();
        useMarket('default');
        useLocale('en');
    });

    it('reads and queries the storage, even at contexts variants don\'t serve', function (string $class): void {
        $wine = reload(wine([
            'locale:en' => ['name' => 'Saperavi'],
            'locale:en|market:default' => ['bottle_name' => 'Saperavi'],
            'locale:de|market:default' => ['bottle_name' => 'Saperawi'],
        ], class: $class));

        // usa is not served: a full-fallback read would throw.
        useMarket('usa');

        expect($wine->getDimensionalValue('bottle_name', ['locale' => 'en'], fallback: ['market']))->toBe('Saperavi')
            ->and($wine->getDimensionalValue('bottle_name', ['locale' => 'ka'], fallback: ['market']))->toBeNull()
            ->and($class::whereDimensional('bottle_name', '=', 'Saperawi', ['locale' => 'de'], fallback: ['market'])->count())->toBe(1);
    })->with([
        'table' => VariantWine::class,
        'json' => VariantJsonWine::class,
        'shared' => VariantSharedWine::class,
    ]);
});
