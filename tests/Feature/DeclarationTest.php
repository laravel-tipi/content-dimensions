<?php

declare(strict_types=1);

use Tipi\ContentDimensions\Attributes\Dimensional;
use Tipi\ContentDimensions\Attributes\FallbackOrder;
use Tipi\ContentDimensions\Attributes\FallbackResolver;
use Tipi\ContentDimensions\Exceptions\AttributeNotDimensionalException;
use Tipi\ContentDimensions\Exceptions\InvalidDimensionalModelException;
use Tipi\ContentDimensions\Resolvers\NestedCandidateResolver;
use Tipi\ContentDimensions\Support\DeclarationReader;
use Tipi\ContentDimensions\Tests\Fixtures\Attributes\Marketable;
use Tipi\ContentDimensions\Tests\Fixtures\Attributes\Translatable;
use Tipi\ContentDimensions\Tests\Fixtures\Models\MethodWine;
use Tipi\ContentDimensions\Tests\Fixtures\Models\MixedWine;
use Tipi\ContentDimensions\Tests\Fixtures\Models\SparklingWine;
use Tipi\ContentDimensions\Tests\Fixtures\Models\Wine;

it('merges the dimensions of every declaration', function (): void {
    $wine = dimensions()->model(Wine::class);

    expect($wine->attributes())->toEqualCanonicalizing(['name', 'bottle_name', 'back_label', 'volume', 'bottle', 'importer_id', 'sponsor_type', 'sponsor_id'])
        ->and($wine->dimensionsOf('name'))->toBe(['locale'])
        ->and($wine->dimensionsOf('volume'))->toBe(['market'])
        ->and($wine->dimensionsOf('bottle'))->toBe(['market'])
        ->and($wine->dimensionsOf('bottle_name'))->toBe(['market', 'locale'])
        ->and($wine->dimensionsOf('back_label'))->toBe(['market', 'locale']);
});

it('orders dimensions by the fallback order, not by declaration', function (): void {
    $this->configureDimensions(['fallback_order' => ['locale', 'market']]);

    expect(dimensions()->model(Wine::class)->dimensionsOf('bottle_name'))->toBe(['locale', 'market'])
        ->and(dimensions()->model(MethodWine::class)->dimensionsOf('bottle_name'))->toBe(['locale', 'market']);

    $this->configureDimensions(['fallback_order' => ['market', 'locale']]);

    expect(dimensions()->model(MethodWine::class)->dimensionsOf('bottle_name'))->toBe(['market', 'locale']);
});

it('leaves other attributes plain', function (): void {
    $wine = dimensions()->model(Wine::class);

    expect($wine->isDimensional('abv'))->toBeFalse()
        ->and($wine->isDimensional('name'))->toBeTrue()
        ->and(fn () => $wine->dimensionsOf('abv'))
        ->toThrow(AttributeNotDimensionalException::class, 'Attribute [abv] of ['.Wine::class.'] does not vary by any dimension');
});

it('reads the method form', function (): void {
    $wine = dimensions()->model(MethodWine::class);

    expect($wine->dimensionsOf('name'))->toBe(['locale'])
        ->and($wine->dimensionsOf('volume'))->toBe(['market'])
        ->and($wine->dimensionsOf('bottle_name'))->toBe(['market', 'locale']);
});

it('merges the method form with attributes', function (): void {
    $wine = dimensions()->model(MixedWine::class);

    expect($wine->attributes())->toEqualCanonicalizing(['name', 'bottle_name', 'volume'])
        ->and($wine->dimensionsOf('bottle_name'))->toBe(['locale'])
        ->and($wine->dimensionsOf('volume'))->toBe(['market']);
});

it('inherits declarations, a redeclared dimension replacing the parent list', function (): void {
    $wine = dimensions()->model(SparklingWine::class);

    expect($wine->attributes())->toEqualCanonicalizing(['name', 'bottle_name', 'back_label', 'volume', 'bottle', 'pressure'])
        ->and($wine->dimensionsOf('bottle_name'))->toBe(['locale'])
        ->and($wine->dimensionsOf('pressure'))->toBe(['market']);
});

it('reads each class once', function (): void {
    expect(DeclarationReader::of(Wine::class))->toBe(DeclarationReader::of(Wine::class))
        ->and(dimensions()->model(Wine::class))->toBe(dimensions()->model(Wine::class));
});

it('requires a declaration', function (): void {
    dimensions()->model(stdClass::class);
})->throws(InvalidDimensionalModelException::class, 'does not declare any dimensional attributes');

it('rejects unknown dimensions', function (): void {
    dimensions()->model((new #[Dimensional('channel', ['name'])] class {})::class);
})->throws(InvalidDimensionalModelException::class, 'dimension [channel] is not registered (registered: [market, locale])');

it('rejects unknown dimensions in the method form', function (): void {
    dimensions()->model((new class
    {
        public static function dimensionalAttributes(): array
        {
            return ['name' => ['channel']];
        }
    })::class);
})->throws(InvalidDimensionalModelException::class, 'dimension [channel] is not registered');

it('rejects unknown dimensions in a fallback order', function (): void {
    dimensions()->model((new #[Translatable(['name'])] #[FallbackOrder(['locale', 'channel'])] class {})::class);
})->throws(InvalidDimensionalModelException::class, 'dimension [channel] is not registered');

it('rejects conflicting and malformed declarations', function (object $model, string $message): void {
    expect(fn () => dimensions()->model($model::class))->toThrow(InvalidDimensionalModelException::class, $message);
})->with([
    'attribute in both forms' => fn () => [
        new #[Translatable(['name'])] class
        {
            public static function dimensionalAttributes(): array
            {
                return ['name' => ['market']];
            }
        },
        '[name] is declared both by dimensionalAttributes() and by #[Dimensional] attributes',
    ],
    'dimension declared twice' => fn () => [
        new #[Translatable(['name'])] #[Dimensional('locale', ['bottle_name'])] class {},
        'dimension [locale] is declared twice',
    ],
    'attribute listed twice' => fn () => [
        new #[Marketable(['volume', 'volume'])] class {},
        'the [market] declaration lists an attribute twice',
    ],
    'empty list' => fn () => [
        new #[Marketable([])] class {},
        'the attribute list of the [market] declaration must be a non-empty list',
    ],
    'json path' => fn () => [
        new #[Marketable(['volume->ml'])] class {},
        'must be non-empty column names',
    ],
    'invalid dimension key' => fn () => [
        new #[Dimensional('Market', ['volume'])] class {},
        '[Market] is not a valid dimension key',
    ],
    'instance method' => fn () => [
        new class
        {
            public function dimensionalAttributes(): array
            {
                return ['name' => ['locale']];
            }
        },
        'dimensionalAttributes() must be public and static',
    ],
    'method not keyed by attribute' => fn () => [
        new class
        {
            public static function dimensionalAttributes(): array
            {
                return [['locale']];
            }
        },
        'must be keyed by attribute (column) names',
    ],
    'method with empty dimensions' => fn () => [
        new class
        {
            public static function dimensionalAttributes(): array
            {
                return ['name' => []];
            }
        },
        '[name] in dimensionalAttributes() must be a non-empty list of dimension keys',
    ],
    'method with a repeated dimension' => fn () => [
        new class
        {
            public static function dimensionalAttributes(): array
            {
                return ['name' => ['locale', 'locale']];
            }
        },
        'lists a dimension twice',
    ],
    'class-level order twice' => fn () => [
        new #[Translatable(['name'])] #[FallbackOrder(['locale', 'market'])] #[FallbackOrder(['market', 'locale'])] class {},
        'the class-level #[FallbackOrder] is declared twice',
    ],
    'attribute order twice' => fn () => [
        new #[Translatable(['name'])] #[FallbackOrder(['locale'], attributes: ['name'])] #[FallbackOrder(['locale'], attributes: ['name'])] class {},
        '#[FallbackOrder] is declared twice for [name]',
    ],
    'order for a plain attribute' => fn () => [
        new #[Translatable(['name'])] #[FallbackOrder(['locale'], attributes: ['abv'])] class {},
        'a fallback override names [abv], which does not vary by any dimension',
    ],
    'resolver for a plain attribute' => fn () => [
        new #[Translatable(['name'])] #[FallbackResolver(NestedCandidateResolver::class, attributes: ['abv'])] class {},
        'a fallback override names [abv]',
    ],
    'invalid resolver' => fn () => [
        new #[Translatable(['name'])] #[FallbackResolver(stdClass::class)] class {},
        '#[FallbackResolver] must name a class implementing',
    ],
    'order missing a dimension' => fn () => [
        new #[Translatable(['bottle_name'])] #[Marketable(['bottle_name'])] #[FallbackOrder(['locale'], attributes: ['bottle_name'])] class {},
        'the fallback order [locale] of [bottle_name] does not list [market]',
    ],
    'order with a repeated dimension' => fn () => [
        new #[Translatable(['name'])] #[FallbackOrder(['locale', 'locale'])] class {},
        '#[FallbackOrder] lists a dimension twice',
    ],
]);
