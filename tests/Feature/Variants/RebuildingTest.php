<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Tipi\ContentDimensions\Tests\Fixtures\Models\VariantJsonWine;
use Tipi\ContentDimensions\Tests\Fixtures\Models\VariantSharedWine;
use Tipi\ContentDimensions\Tests\Fixtures\Models\VariantWine;
use Tipi\ContentDimensions\Variants\VariantRegistry;

/*
 | php artisan content-dimensions:rebuild recomputes every variant.
 */

beforeEach(function (): void {
    $this->useVariants();
});

dataset('variant storages', [
    'table' => VariantWine::class,
    'json' => VariantJsonWine::class,
    'shared' => VariantSharedWine::class,
]);

/**
 * @param  class-string  $class
 */
function emptyVariants(string $class): void
{
    foreach (app(VariantRegistry::class)->layout($class)->tables as $table) {
        DB::table($table->name)->delete();
    }
}

it('recomputes every model\'s variants', function (string $class): void {
    $wines = array_map(static fn (string $name) => wine(['locale:en' => ['name' => $name], 'market:default' => ['volume' => 750]], class: $class), ['Kisi', 'Saperavi', 'Mukuzani']);
    $expected = array_map(static fn ($wine): array => [variantRows($wine, 'locale'), variantRows($wine, 'market')], $wines);

    emptyVariants($class);

    $this->artisan('content-dimensions:rebuild', ['models' => [$class], '--chunk' => 2])->assertSuccessful();

    expect(array_map(static fn ($wine): array => [variantRows($wine, 'locale'), variantRows($wine, 'market')], $wines))->toBe($expected);
})->with('variant storages');

it('rebuilds models that exist at no context too', function (string $class): void {
    $wine = wine(['market:default' => ['volume' => 750]], class: $class);
    emptyVariants($class);

    $this->artisan('content-dimensions:rebuild', ['models' => [$class]])->assertSuccessful();

    expect(variantRows($wine, 'market'))->toHaveCount(3)
        ->and(variantRows($wine, 'locale'))->toBe([]);
})->with('variant storages');

it('follows a change of the served values', function (): void {
    $wine = wine(['locale:en' => ['name' => 'Saperavi'], 'market:default' => ['volume' => 750]], class: VariantJsonWine::class);

    $this->configureDimensions(['variants.served' => ['market' => ['default', 'usa'], 'locale' => ['en', 'de', 'ka']]]);
    $this->artisan('content-dimensions:rebuild', ['models' => [VariantJsonWine::class]])
        ->expectsOutputToContain('pruned 2 variants of unserved contexts')
        ->assertSuccessful();

    expect(array_keys(variantRows($wine, 'market')))->toBe(['default', 'usa']);
});

it('rebuilds every configured model by default', function (): void {
    $wine = wine(['locale:en' => ['name' => 'Saperavi']], class: VariantWine::class);
    emptyVariants(VariantWine::class);

    $this->artisan('content-dimensions:rebuild')->assertSuccessful();

    expect(variantRows($wine, 'locale'))->toHaveCount(3);
});

it('refuses models that are not configured', function (): void {
    $this->artisan('content-dimensions:rebuild', ['models' => ['App\\Models\\Unknown']])->assertFailed();
});
