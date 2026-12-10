<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Benchmarks;

/**
 * The benchmark's markets and locales: what an international catalog
 * might have.
 *
 * Markets (20) form a tree up to four deep:
 *
 *     default
 *     ├── europe ── dach (germany, austria, switzerland), nordics (sweden, norway), france, italy
 *     ├── americas ── latam (brazil, mexico), usa
 *     └── asia-pacific ── sea (singapore), japan
 *
 * Locales (40): 20 languages and 20 regional variants. A regional variant
 * falls back to its language, and every language to English:
 * de-AT → de → en. Each market supports 20 locales: its own, then others
 * in a fixed order.
 */
final class Catalog
{
    public const array PARENTS = [
        'default' => null,
        'europe' => 'default', 'americas' => 'default', 'asia-pacific' => 'default',
        'dach' => 'europe', 'nordics' => 'europe', 'latam' => 'americas', 'sea' => 'asia-pacific',
        'germany' => 'dach', 'austria' => 'dach', 'switzerland' => 'dach',
        'sweden' => 'nordics', 'norway' => 'nordics', 'france' => 'europe', 'italy' => 'europe',
        'brazil' => 'latam', 'mexico' => 'latam', 'usa' => 'americas',
        'singapore' => 'sea', 'japan' => 'asia-pacific',
    ];

    public const array LANGUAGES = [
        'en', 'de', 'fr', 'it', 'es', 'pt', 'sv', 'no', 'da', 'fi',
        'nl', 'pl', 'cs', 'ja', 'zh', 'ko', 'th', 'id', 'ms', 'tr',
    ];

    public const array VARIANTS = [
        'de-AT', 'de-CH', 'fr-CH', 'it-CH', 'en-US', 'en-GB', 'en-SG', 'zh-SG', 'ms-SG', 'pt-BR',
        'es-MX', 'es-US', 'fr-CA', 'en-CA', 'sv-FI', 'nl-BE', 'fr-BE', 'en-IE', 'es-AR', 'pt-PT',
    ];

    /**
     * Each market's own locales, before the others.
     */
    private const array OWN = [
        'default' => ['en'], 'europe' => ['en', 'de', 'fr', 'it'], 'americas' => ['en', 'es', 'pt'], 'asia-pacific' => ['en', 'ja', 'zh'],
        'dach' => ['de', 'de-AT', 'de-CH'], 'nordics' => ['sv', 'no', 'da', 'fi'], 'latam' => ['es', 'pt-BR', 'es-MX'], 'sea' => ['en-SG', 'zh-SG', 'ms-SG'],
        'germany' => ['de'], 'austria' => ['de-AT', 'de'], 'switzerland' => ['de-CH', 'fr-CH', 'it-CH'],
        'sweden' => ['sv'], 'norway' => ['no'], 'france' => ['fr'], 'italy' => ['it'],
        'brazil' => ['pt-BR', 'pt'], 'mexico' => ['es-MX', 'es'], 'usa' => ['en-US', 'es-US'],
        'singapore' => ['en-SG', 'zh-SG', 'ms-SG'], 'japan' => ['ja'],
    ];

    /**
     * @return list<string>
     */
    public static function markets(): array
    {
        return array_keys(self::PARENTS);
    }

    /**
     * @return list<string> The market's ancestors, nearest first.
     */
    public static function marketFallbacks(string $market): array
    {
        $chain = [];

        for ($parent = self::PARENTS[$market] ?? null; $parent !== null; $parent = self::PARENTS[$parent]) {
            $chain[] = $parent;
        }

        return $chain;
    }

    /**
     * @return list<string> Markets at the given depth (0: default, 1: regions, …).
     */
    public static function marketsAtDepth(int $depth): array
    {
        return array_values(array_filter(self::markets(), static fn (string $market): bool => count(self::marketFallbacks($market)) === $depth));
    }

    /**
     * @return list<string> Markets without children.
     */
    public static function leaves(): array
    {
        $parents = array_filter(self::PARENTS);

        return array_values(array_filter(self::markets(), static fn (string $market): bool => ! in_array($market, $parents, true)));
    }

    /**
     * @return list<string>
     */
    public static function locales(): array
    {
        return [...self::LANGUAGES, ...self::VARIANTS];
    }

    /**
     * @return list<string> de-AT → [de, en]; de → [en]; en → [].
     */
    public static function localeFallbacks(string $locale): array
    {
        if ($locale === 'en') {
            return [];
        }

        $language = explode('-', $locale)[0];

        return $language === $locale || $language === 'en' ? ['en'] : [$language, 'en'];
    }

    /**
     * @return list<string> The locales the market sells in.
     */
    public static function ownLocales(string $market): array
    {
        return self::OWN[$market];
    }

    /**
     * @return list<string> The 20 locales the market supports.
     */
    public static function localesOf(string $market): array
    {
        $locales = self::OWN[$market];

        foreach (self::locales() as $locale) {
            if (count($locales) === 20) {
                break;
            }

            if (! in_array($locale, $locales, true)) {
                $locales[] = $locale;
            }
        }

        return $locales;
    }
}
