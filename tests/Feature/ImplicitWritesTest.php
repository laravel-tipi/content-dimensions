<?php

declare(strict_types=1);

use Tipi\ContentDimensions\Exceptions\AttributeNotDimensionalException;
use Tipi\ContentDimensions\Tests\Fixtures\Dimensions\MarketDimension;
use Tipi\ContentDimensions\Tests\Fixtures\Models\Wine;

it('allows implicit writes only when every dimension of the attribute allows them', function (): void {
    $wine = dimensions()->model(Wine::class);

    // locale allows implicit writes, market does not.
    expect($wine->allowsImplicitWrites('name'))->toBeTrue()
        ->and($wine->allowsImplicitWrites('volume'))->toBeFalse()
        ->and($wine->allowsImplicitWrites('bottle_name'))->toBeFalse();
});

it('follows the dimensions', function (): void {
    app(MarketDimension::class)->implicitWrites = true;

    $wine = dimensions()->model(Wine::class);

    expect($wine->allowsImplicitWrites('volume'))->toBeTrue()
        ->and($wine->allowsImplicitWrites('bottle_name'))->toBeTrue();
});

it('rejects plain attributes', function (): void {
    dimensions()->model(Wine::class)->allowsImplicitWrites('abv');
})->throws(AttributeNotDimensionalException::class);
