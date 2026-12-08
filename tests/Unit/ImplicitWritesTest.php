<?php

declare(strict_types=1);

use Tipi\ContentDimensions\ImplicitWrites;
use Tipi\ContentDimensions\Tests\Fixtures\Dimensions\CallbackDimension;

$allows = new CallbackDimension('locale', implicitWrites: true);
$forbids = new CallbackDimension('market', implicitWrites: false);

it('allows implicit writes when every dimension allows them', function () use ($allows): void {
    expect(ImplicitWrites::allowed([$allows]))->toBeTrue()
        ->and(ImplicitWrites::allowed([$allows, new CallbackDimension('channel')]))->toBeTrue();
});

it('forbids implicit writes when any dimension forbids them', function () use ($allows, $forbids): void {
    expect(ImplicitWrites::allowed([$forbids]))->toBeFalse()
        ->and(ImplicitWrites::allowed([$allows, $forbids]))->toBeFalse()
        ->and(ImplicitWrites::allowed([$forbids, $allows]))->toBeFalse();
});

it('allows implicit writes without dimensions', function (): void {
    expect(ImplicitWrites::allowed([]))->toBeTrue();
});
