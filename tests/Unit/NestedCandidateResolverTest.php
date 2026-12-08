<?php

declare(strict_types=1);

use Tipi\ContentDimensions\Resolvers\NestedCandidateResolver;

$market = ['germany', 'eu', 'europe', 'default'];
$locale = ['de', 'en'];

it('varies the first dimension fastest: market gives way first', function () use ($market, $locale): void {
    $candidates = (new NestedCandidateResolver)->candidates(['market' => $market, 'locale' => $locale]);

    expect(keys($candidates))->toBe([
        'locale:de|market:germany',
        'locale:de|market:eu',
        'locale:de|market:europe',
        'locale:de|market:default',
        'locale:en|market:germany',
        'locale:en|market:eu',
        'locale:en|market:europe',
        'locale:en|market:default',
    ]);
});

it('varies the first dimension fastest: locale gives way first', function () use ($market, $locale): void {
    $candidates = (new NestedCandidateResolver)->candidates(['locale' => $locale, 'market' => $market]);

    expect(keys($candidates))->toBe([
        'locale:de|market:germany',
        'locale:en|market:germany',
        'locale:de|market:eu',
        'locale:en|market:eu',
        'locale:de|market:europe',
        'locale:en|market:europe',
        'locale:de|market:default',
        'locale:en|market:default',
    ]);
});

it('follows a single chain', function () use ($market): void {
    expect(keys((new NestedCandidateResolver)->candidates(['market' => $market])))
        ->toBe(['market:germany', 'market:eu', 'market:europe', 'market:default']);
});

it('tries only the coordinate itself when no dimension falls back', function (): void {
    expect(keys((new NestedCandidateResolver)->candidates(['market' => ['default'], 'locale' => ['en']])))
        ->toBe(['locale:en|market:default']);
});

it('gives the empty coordinate for no dimensions', function (): void {
    expect(keys((new NestedCandidateResolver)->candidates([])))->toBe(['']);
});

it('handles any number of dimensions', function (): void {
    $candidates = (new NestedCandidateResolver)->candidates([
        'channel' => ['app', 'web'],
        'market' => ['eu', 'default'],
        'locale' => ['de', 'en'],
    ]);

    expect($candidates)->toHaveCount(8)
        ->and(keys(array_slice($candidates, 0, 3)))->toBe([
            'channel:app|locale:de|market:eu',
            'channel:web|locale:de|market:eu',
            'channel:app|locale:de|market:default',
        ]);
});
