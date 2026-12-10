<?php

declare(strict_types=1);

use Tipi\ContentDimensions\Tests\Fixtures\Models\VariantSoftJsonWine;
use Tipi\ContentDimensions\Tests\Fixtures\Models\VariantUlidSharedWine;

/*
 | Variants with ULID keys and soft deletes.
 */

it('works with ULID keys', function (): void {
    $this->useVariants(['polymorphic.key_type' => 'ulid']);

    $wines = array_map(static fn (string $name) => wine(['locale:en' => ['name' => $name], 'market:default' => ['volume' => 750]], class: VariantUlidSharedWine::class), ['Kisi', 'Saperavi']);

    useLocale('ka');

    expect(VariantUlidSharedWine::query()->orderByDimensional('name')->get()->map->name->all())->toBe(['Kisi', 'Saperavi'])
        ->and(VariantUlidSharedWine::query()->whereDimensional('name', '=', 'Saperavi')->first()?->getKey())->toBe($wines[1]->getKey())
        ->and(variantRows($wines[0], 'locale'))->toHaveCount(3);

    $wines[0]->delete();

    expect(variantRows($wines[0], 'locale'))->toBe([])
        ->and(VariantUlidSharedWine::query()->count())->toBe(1);
});

it('keeps the variants of soft-deleted models until they are deleted for good', function (): void {
    $this->useVariants();
    $wine = wine(['locale:en' => ['name' => 'Saperavi']], class: VariantSoftJsonWine::class);

    $wine->delete();

    expect(VariantSoftJsonWine::query()->count())->toBe(0)
        ->and(VariantSoftJsonWine::withTrashed()->whereDimensional('name', '=', 'Saperavi')->count())->toBe(1)
        ->and(variantRows($wine, 'locale'))->toHaveCount(3);

    $wine->restore();

    expect(VariantSoftJsonWine::query()->whereDimensional('name', '=', 'Saperavi')->count())->toBe(1);

    $wine->forceDelete();

    expect(variantRows($wine, 'locale'))->toBe([]);
});
