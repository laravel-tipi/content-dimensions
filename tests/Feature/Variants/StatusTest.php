<?php

declare(strict_types=1);

use Tipi\ContentDimensions\Tests\Fixtures\Models\VariantJsonWine;
use Tipi\ContentDimensions\Tests\Fixtures\Models\VariantSharedWine;
use Tipi\ContentDimensions\Tests\Fixtures\Models\VariantWine;
use Tipi\ContentDimensions\Variants\VariantStates;

/*
 | content-dimensions:status: whether each model's variants match its
 | current structure. A rebuild records the structure.
 */

beforeEach(function (): void {
    $this->useVariants();
});

it('reports models never rebuilt', function (): void {
    $this->artisan('content-dimensions:status')
        ->expectsOutputToContain('never rebuilt')
        ->assertFailed();
});

it('reports current variants after a rebuild', function (): void {
    $this->artisan('content-dimensions:rebuild')->assertSuccessful();

    $this->artisan('content-dimensions:status')
        ->expectsOutputToContain('current')
        ->doesntExpectOutputToContain('stale')
        ->assertSuccessful();
});

it('reports stale variants when the served values change', function (): void {
    $this->artisan('content-dimensions:rebuild')->assertSuccessful();
    $this->configureDimensions(['variants.served' => ['market' => ['default', 'germany'], 'locale' => ['en', 'de', 'ka']]]);

    expect(app(VariantStates::class)->state(VariantWine::class))->toBe(VariantStates::STALE);

    $this->artisan('content-dimensions:status')->expectsOutputToContain('stale')->assertFailed();
    $this->artisan('content-dimensions:rebuild')->assertSuccessful();
    $this->artisan('content-dimensions:status')->assertSuccessful();
});

it('reports stale variants when the fallback order changes', function (): void {
    $this->artisan('content-dimensions:rebuild')->assertSuccessful();

    // Every locale in the current market before another market.
    $this->configureDimensions(['fallback_order' => ['locale', 'market']]);

    expect(app(VariantStates::class)->state(VariantJsonWine::class))->toBe(VariantStates::STALE);
});

it('keeps fingerprints apart per model', function (): void {
    $states = app(VariantStates::class);

    expect($states->fingerprint(VariantWine::class))->toBe($states->fingerprint(VariantWine::class))
        ->and($states->fingerprint(VariantWine::class))->not->toBe($states->fingerprint(VariantSharedWine::class));
});

it('warns about dimensions whose fallbacks depend on the context', function (): void {
    $this->artisan('content-dimensions:rebuild')->assertSuccessful();
    $this->artisan('content-dimensions:status')->doesntExpectOutputToContain('depend on the context')->assertSuccessful();

    dimensions()->get('locale')->contextual = true;

    $this->artisan('content-dimensions:status')
        ->expectsOutputToContain('fallbacks of [locale] depend on the context')
        ->assertSuccessful();
});
