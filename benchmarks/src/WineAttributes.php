<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Benchmarks;

/**
 * The wine's attributes: what KGM's wines need.
 */
final class WineAttributes
{
    /**
     * Short strings (VARCHAR 255).
     */
    public const array STRINGS = [
        'title', 'name', 'slug', 'vinification_method', 'colour', 'sweetness', 'wine_style',
        'fermentation_method', 'maturation_method', 'maturation_vessel', 'perceived_acidity',
        'perceived_tannins', 'body', 'ageing_potential', 'bottle_type', 'bottle_shape',
        'bottle_name', 'bottle_closure', 'status',
    ];

    /**
     * Long strings (TEXT).
     */
    public const array TEXTS = [
        'short_description', 'long_description', 'harvest_notes', 'oak_details', 'winemakers_notes',
        'eye', 'nose', 'palate', 'finish', 'food_pairings',
    ];

    public const array INTEGERS = [
        'abv_min', 'abv_max', 'serving_temperature_min', 'serving_temperature_max',
        'bottle_volume', 'gross_weight', 'vintage', 'sort_order',
    ];

    public const array USERS = ['created_by', 'updated_by', 'published_by', 'approved_by', 'archived_by', 'deleted_by'];

    public const array DATES = ['published_at', 'archived_at', 'approved_at'];

    /**
     * Dimensional in the package's cases.
     */
    public const array LOCALE = [
        'name', 'oak_details', 'winemakers_notes', 'eye', 'nose', 'palate', 'body', 'finish',
        'ageing_potential', 'perceived_acidity', 'perceived_tannins', 'food_pairings',
        'short_description', 'long_description',
    ];

    public const array MARKET = ['bottle_volume', 'gross_weight'];

    public const array MARKET_LOCALE = ['bottle_type', 'bottle_shape', 'bottle_name', 'bottle_closure'];

    /**
     * @return list<string>
     */
    public static function dimensional(): array
    {
        return [...self::LOCALE, ...self::MARKET, ...self::MARKET_LOCALE];
    }

    public static function isDimensional(string $attribute): bool
    {
        return in_array($attribute, self::dimensional(), true);
    }

    /**
     * The column type of an attribute: string, text or integer.
     */
    public static function type(string $attribute): string
    {
        return match (true) {
            in_array($attribute, self::TEXTS, true) => 'text',
            in_array($attribute, self::INTEGERS, true) => 'integer',
            default => 'string',
        };
    }
}
