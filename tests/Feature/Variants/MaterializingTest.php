<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Tipi\ContentDimensions\Tests\Fixtures\Models\VariantJsonWine;
use Tipi\ContentDimensions\Tests\Fixtures\Models\VariantSharedWine;
use Tipi\ContentDimensions\Tests\Fixtures\Models\VariantWine;
use Tipi\ContentDimensions\Variants\Materializer;
use Tipi\ContentDimensions\Variants\VariantRegistry;

/*
 | Saves materialize the variants: for each served context (markets
 | default, germany, russia; locales en, de, ka), what a read there
 | resolves, with fallback.
 */

beforeEach(function (): void {
    $this->useVariants();
});

dataset('variant storages', [
    'table' => VariantWine::class,
    'json' => VariantJsonWine::class,
    'shared' => VariantSharedWine::class,
]);

it('serves every combination of the served values', function (): void {
    $layout = app(VariantRegistry::class)->layout(VariantWine::class);

    expect(keys(app(Materializer::class)->contexts($layout->tables['locale,market'])))->toBe([
        'locale:en|market:default', 'locale:en|market:germany', 'locale:en|market:russia',
        'locale:de|market:default', 'locale:de|market:germany', 'locale:de|market:russia',
        'locale:ka|market:default', 'locale:ka|market:germany', 'locale:ka|market:russia',
    ]);
});

it('stores what each served context resolves when a model is created', function (string $class): void {
    $wine = wine([
        'locale:en' => ['name' => 'Saperavi'],
        'locale:de' => ['name' => 'Saperawi'],
        'market:default' => ['volume' => 750],
        'market:europe' => ['volume' => 700],
    ], class: $class);

    expect(variantRows($wine, 'locale'))->toBe([
        'de' => ['name' => 'Saperawi', 'name_src' => 'locale:de'],
        'en' => ['name' => 'Saperavi', 'name_src' => 'locale:en'],
        'ka' => ['name' => 'Saperavi', 'name_src' => 'locale:en'],
    ])->and(variantRows($wine, 'market'))->toBe([
        'default' => ['volume' => 750, 'volume_src' => 'market:default'],
        'germany' => ['volume' => 700, 'volume_src' => 'market:europe'],
        'russia' => ['volume' => 750, 'volume_src' => 'market:default'],
    ])->and(variantRows($wine, 'locale,market'))->toBe([]);
})->with('variant storages');

it('points to long values instead of copying them', function (string $class): void {
    $wine = wine([
        'locale:en|market:default' => ['bottle_name' => 'Bordeaux', 'back_label' => 'A long text'],
        'locale:de|market:germany' => ['back_label' => 'Ein langer Text'],
    ], attributes: [], class: $class);

    expect(variantRows($wine, 'locale,market'))->toMatchArray([
        'de|germany' => ['bottle_name' => 'Bordeaux', 'bottle_name_src' => 'locale:en|market:default', 'back_label_src' => 'locale:de|market:germany'],
        'en|russia' => ['bottle_name' => 'Bordeaux', 'bottle_name_src' => 'locale:en|market:default', 'back_label_src' => 'locale:en|market:default'],
    ]);
})->with('variant storages');

it('leaves out the contexts where a required attribute resolves nothing', function (string $class): void {
    $wine = wine(['market:default' => ['volume' => 750]], class: $class);

    expect(variantRows($wine, 'locale'))->toBe([])
        ->and(variantRows($wine, 'market'))->toHaveCount(3);

    $wine->setDimensionalValue('name', ['locale' => 'de'], 'Saperawi')->save();

    expect(array_keys(variantRows($wine, 'locale')))->toBe(['de']);
})->with('variant storages');

it('recomputes the contexts a change reaches', function (string $class): void {
    $wine = wine([
        'locale:en' => ['name' => 'Saperavi'],
        'locale:de' => ['name' => 'Saperawi'],
        'market:default' => ['volume' => 750],
    ], class: $class);

    $wine->setDimensionalValue('name', ['locale' => 'en'], 'Saperavi Reserve')
        ->setDimensionalValue('volume', ['market' => 'europe'], 700)
        ->save();

    expect(variantRows($wine, 'locale'))->toBe([
        'de' => ['name' => 'Saperawi', 'name_src' => 'locale:de'],
        'en' => ['name' => 'Saperavi Reserve', 'name_src' => 'locale:en'],
        'ka' => ['name' => 'Saperavi Reserve', 'name_src' => 'locale:en'],
    ])->and(variantRows($wine, 'market'))->toBe([
        'default' => ['volume' => 750, 'volume_src' => 'market:default'],
        'germany' => ['volume' => 700, 'volume_src' => 'market:europe'],
        'russia' => ['volume' => 750, 'volume_src' => 'market:default'],
    ]);
})->with('variant storages');

it('falls back again when a value is forgotten', function (string $class): void {
    $wine = wine(['locale:en' => ['name' => 'Saperavi'], 'locale:de' => ['name' => 'Saperawi']], class: $class);

    $wine->forgetDimensionalValue('name', ['locale' => 'de'])->save();

    expect(variantRows($wine, 'locale')['de'])->toBe(['name' => 'Saperavi', 'name_src' => 'locale:en']);
})->with('variant storages');

it('writes only the affected contexts', function (): void {
    $wine = wine(['locale:en' => ['name' => 'Saperavi'], 'locale:de' => ['name' => 'Saperawi']], class: VariantWine::class);
    $table = app(VariantRegistry::class)->layout(VariantWine::class)->tables['locale'];
    $writes = [];

    DB::listen(static function ($query) use (&$writes, $table): void {
        if (str_contains($query->sql, $table->name)) {
            $writes[] = $query->bindings;
        }
    });

    $wine->setDimensionalValue('name', ['locale' => 'de'], 'Saperawi Reserve')->save();

    // de only: en and ka don't fall back to de.
    expect($writes)->toHaveCount(1)
        ->and(variantRows($wine, 'locale')['ka'])->toBe(['name' => 'Saperavi', 'name_src' => 'locale:en']);
});

it('deletes the variants with the model', function (string $class): void {
    $wine = wine(['locale:en' => ['name' => 'Saperavi'], 'market:default' => ['volume' => 750]], class: $class);
    $other = wine(['locale:en' => ['name' => 'Kisi']], class: $class);

    $wine->delete();

    expect(variantRows($wine, 'locale'))->toBe([])
        ->and(variantRows($wine, 'market'))->toBe([])
        ->and(variantRows($other, 'locale'))->toHaveCount(3);
})->with('variant storages');

// JSON storage: its own column has no length limit.
it('refuses a copied value longer than its column', function (): void {
    wine(['locale:en' => ['name' => str_repeat('x', 256)]], class: VariantJsonWine::class);
})->throws(LogicException::class, 'longer than its copied variant column');

it('writes nothing when the save fails', function (): void {
    $wine = wine(['locale:en' => ['name' => 'Saperavi']], class: VariantJsonWine::class);

    try {
        $wine->setDimensionalValue('name', ['locale' => 'en'], str_repeat('x', 300))->save();
    } catch (LogicException) {
    }

    expect(variantRows($wine, 'locale')['en'])->toBe(['name' => 'Saperavi', 'name_src' => 'locale:en'])
        ->and(reload($wine)->getDimensionalValue('name', ['locale' => 'en']))->toBe('Saperavi');
});

it('materializes what is stored, not what a stale copy holds', function (string $class): void {
    $wine = wine(['locale:en' => ['name' => 'Saperavi'], 'locale:en|market:default' => ['bottle_name' => 'Classic']], class: $class);
    $stale = reload($wine);
    $stale->getDimensionalValues();

    // Another process changes bottle_name meanwhile.
    reload($wine)->setDimensionalValue('bottle_name', ['market' => 'default', 'locale' => 'en'], 'Reserve')->save();

    // The stale copy changes another attribute of the same variants table.
    $stale->setDimensionalValue('back_label', ['market' => 'default', 'locale' => 'en'], 'Dry')->save();

    expect(variantRows($wine, 'locale,market')['en|default'])->toMatchArray(['bottle_name' => 'Reserve']);
})->with('variant storages');
