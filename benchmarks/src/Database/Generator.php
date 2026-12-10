<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Benchmarks\Database;

use Tipi\ContentDimensions\Benchmarks\Catalog;

/**
 * The catalog's data, the same for every case and every run: each record
 * is a function of its id (and a fixed seed), so workers can generate any
 * range in parallel.
 *
 * A wine has, like a real catalog:
 *
 * - locale attributes in English and German always, plus 0–6 other locales
 *   (5 on average), never de-AT;
 * - market attributes in the default market and Germany always, each
 *   region 50%, each sub-region 30%, each other country 10%; never in DACH
 *   or Austria;
 * - market × locale attributes (bottle_*) in (default, en) and (germany,
 *   de) always, otherwise in a market's own locales: region 10%,
 *   sub-region 5%, country 2%; never in DACH, Austria or de-AT.
 *
 * So reading at germany/de needs no fallback, and austria/de-AT always
 * falls back (de-AT → de; austria → dach → europe → default). The baseline
 * stores the (default, en) values in its columns.
 *
 * Text lengths (characters): long_description 800–1,500,
 * short_description 150–250, eye/nose/palate/finish 80–200,
 * winemakers_notes 200–400, oak_details 60–150, food_pairings 60–120,
 * harvest_notes 150–300; about 2.5 KB of text per locale.
 */
final class Generator
{
    public const int BRANDS = 5000;

    public const int GRAPES = 1500;

    public const int COUNTRIES = 30;

    public const int REGIONS_PER_COUNTRY = 10;

    public const int APPELLATIONS_PER_REGION = 9;

    public const int USERS = 200;

    /**
     * Media ids per wine and market: wine N's media in the default market
     * have ids (N-1)*12+1 … +4, in Germany +5 … +8, in Europe +9 … +12.
     */
    public const int MEDIA_SLOTS = 4;

    /**
     * The markets wines have media in (market-dimensional in the package's
     * cases; the baseline has the default market's).
     */
    public const array MEDIA_MARKETS = ['default', 'germany', 'europe'];

    private const array WORDS = [
        'ripe', 'black', 'cherry', 'plum', 'cassis', 'blackberry', 'raspberry', 'strawberry', 'violet', 'rose',
        'cedar', 'tobacco', 'leather', 'graphite', 'pencil', 'shavings', 'vanilla', 'clove', 'cinnamon', 'pepper',
        'licorice', 'mocha', 'espresso', 'chocolate', 'earth', 'forest', 'floor', 'truffle', 'mushroom', 'smoke',
        'mineral', 'flint', 'chalk', 'slate', 'saline', 'citrus', 'lemon', 'lime', 'grapefruit', 'orange',
        'peel', 'apple', 'pear', 'quince', 'peach', 'apricot', 'nectarine', 'pineapple', 'mango', 'passion',
        'fruit', 'honey', 'beeswax', 'brioche', 'toast', 'almond', 'hazelnut', 'butter', 'cream', 'acacia',
        'elderflower', 'herbs', 'thyme', 'rosemary', 'sage', 'mint', 'eucalyptus', 'garrigue', 'olive', 'tapenade',
        'with', 'and', 'a', 'of', 'the', 'on', 'in', 'notes', 'hints', 'layers', 'touch', 'core', 'aromas',
        'palate', 'finish', 'tannins', 'acidity', 'structure', 'texture', 'balance', 'length', 'freshness', 'depth',
        'firm', 'silky', 'velvety', 'polished', 'grippy', 'fine-grained', 'supple', 'round', 'lively', 'crisp',
        'elegant', 'powerful', 'concentrated', 'complex', 'harmonious', 'persistent', 'long', 'vibrant', 'precise', 'generous',
        'Chardonnay', 'Riesling', 'Pinot', 'Noir', 'Cabernet', 'Sauvignon', 'Merlot', 'Syrah', 'Grenache', 'Nebbiolo',
        'Sangiovese', 'Tempranillo', 'Malbec', 'Zweigelt', 'Gruner', 'Veltliner', 'Blaufrankisch', 'Chenin', 'Blanc', 'Semillon',
        'barrel', 'oak', 'French', 'American', 'new', 'old', 'months', 'aged', 'fermented', 'lees',
        'vineyard', 'slopes', 'terroir', 'vintage', 'harvest', 'hand-picked', 'selection', 'estate', 'old-vine', 'organic',
    ];

    private const array NAME_WORDS = [
        'Chateau', 'Domaine', 'Clos', 'Weingut', 'Tenuta', 'Bodega', 'Quinta', 'Cuvee', 'Reserve', 'Grand',
        'Vieilles', 'Vignes', 'Hill', 'Ridge', 'Valley', 'Stone', 'River', 'Oak', 'Saint', 'Mont',
        'Rosso', 'Blanco', 'Rouge', 'Blanc', 'Rot', 'Weiss', 'Alto', 'Terra', 'Sol', 'Luna',
        'Aurora', 'Ember', 'Silver', 'Golden', 'Iron', 'Falcon', 'Heron', 'Fox', 'Wolf', 'Eagle',
    ];

    private const array POOLS = [
        'long_description' => [800, 1500],
        'short_description' => [150, 250],
        'tasting' => [80, 200],
        'winemakers_notes' => [200, 400],
        'oak_details' => [60, 150],
        'food_pairings' => [60, 120],
        'harvest_notes' => [150, 300],
        'phrase' => [10, 30],
        'name' => [12, 40],
    ];

    private const int POOL_SIZE = 3000;

    /**
     * @var array<string, list<string>>
     */
    private array $pools = [];

    /**
     * @var array<string, array{0: int, 1: list<string>}> market => [depth, own locales]
     */
    private array $markets = [];

    /**
     * @var list<string>
     */
    private array $extraLocales;

    public function __construct()
    {
        mt_srand(20261209);

        foreach (self::POOLS as $pool => [$min, $max]) {
            for ($i = 0; $i < self::POOL_SIZE; $i++) {
                $this->pools[$pool][] = $pool === 'name' ? self::name($min, $max) : self::text($min, $max);
            }
        }

        foreach (Catalog::markets() as $market) {
            $this->markets[$market] = [count(Catalog::marketFallbacks($market)), Catalog::ownLocales($market)];
        }

        $this->extraLocales = array_values(array_diff(Catalog::locales(), ['en', 'de', 'de-AT']));
    }

    /**
     * Coordinate keys as the package writes them: dimension keys sorted.
     */
    public static function localeKey(string $locale): string
    {
        return "locale:{$locale}";
    }

    public static function marketKey(string $market): string
    {
        return "market:{$market}";
    }

    public static function marketLocaleKey(string $market, string $locale): string
    {
        return "locale:{$locale}|market:{$market}";
    }

    public static function placeCount(): int
    {
        return self::COUNTRIES * (1 + self::REGIONS_PER_COUNTRY * (1 + self::APPELLATIONS_PER_REGION));
    }

    /**
     * A wine.
     *
     * - columns: the non-dimensional columns;
     * - values: coordinate key => dimensional attribute => value;
     * - grapes: [grape variety id, percentage];
     * - media: [media row, collection, sort order, market].
     *
     * @return array{columns: array<string, mixed>, values: array<string, array<string, mixed>>, grapes: list<array{0: int, 1: float}>, media: list<array{0: array<string, mixed>, 1: string, 2: int, 3: string}>}
     */
    public function wine(int $id): array
    {
        mt_srand($id * 2 + 1);

        $vintage = mt_rand(1990, 2023);
        $status = self::pick(['published' => 80, 'draft' => 10, 'archived' => 10]);
        $created = 1_600_000_000 + $id * 60;
        $date = static fn (int $timestamp): string => gmdate('Y-m-d H:i:s', $timestamp);
        $user = static fn (): int => mt_rand(1, self::USERS);
        $appellation = mt_rand(1, self::COUNTRIES * self::REGIONS_PER_COUNTRY * self::APPELLATIONS_PER_REGION);
        $abv = mt_rand(11, 14);
        $temperature = mt_rand(8, 16);
        $deleted = mt_rand(1, 100) <= 2;

        $columns = [
            'id' => $id,
            'title' => $this->from('name').' '.$vintage,
            'slug' => "wine-{$id}",
            'vinification_method' => self::any(['traditional', 'carbonic maceration', 'skin contact', 'whole bunch', 'saignee']),
            'colour' => self::any(['red', 'white', 'rose', 'orange']),
            'sweetness' => self::any(['dry', 'off-dry', 'medium', 'sweet']),
            'wine_style' => self::any(['still', 'sparkling', 'fortified', 'dessert']),
            'harvest_notes' => $this->from('harvest_notes'),
            'fermentation_method' => self::any(['stainless steel', 'oak vat', 'concrete egg', 'amphora']),
            'maturation_method' => self::any(['barrel', 'tank', 'bottle', 'solera']),
            'maturation_vessel' => self::any(['barrique', 'foudre', 'puncheon', 'stainless steel tank']),
            'status' => $status,
            'abv_min' => $abv,
            'abv_max' => $abv + 1,
            'serving_temperature_min' => $temperature,
            'serving_temperature_max' => $temperature + 2,
            'vintage' => $vintage,
            'sort_order' => mt_rand(0, 1000),
            'is_featured' => mt_rand(1, 100) <= 5,
            'brand_id' => mt_rand(1, self::BRANDS),
            'region_id' => $this->regionOf($appellation),
            'region_of_appellation_id' => $this->appellationId($appellation),
            'created_by' => $user(),
            'updated_by' => $user(),
            'published_by' => $status === 'published' ? $user() : null,
            'approved_by' => $status === 'published' ? $user() : null,
            'archived_by' => $status === 'archived' ? $user() : null,
            'deleted_by' => $deleted ? $user() : null,
            'published_at' => $status === 'published' ? $date($created + 86_400) : null,
            'archived_at' => $status === 'archived' ? $date($created + 172_800) : null,
            'approved_at' => $status === 'published' ? $date($created + 43_200) : null,
            'created_at' => $date($created),
            'updated_at' => $date($created + 3_600),
            'deleted_at' => $deleted ? $date($created + 259_200) : null,
        ];

        $values = [];
        $name = $this->from('name');

        $locales = ['en', 'de'];

        for ($extra = mt_rand(0, 6); $extra > 0; $extra--) {
            $locales[] = $this->extraLocales[mt_rand(0, count($this->extraLocales) - 1)];
        }

        foreach (array_unique($locales) as $locale) {
            $values[self::localeKey($locale)] = [
                'name' => $locale === 'en' ? $name : "{$name} ({$locale})",
                'oak_details' => $this->from('oak_details'),
                'winemakers_notes' => $this->from('winemakers_notes'),
                'eye' => $this->from('tasting'),
                'nose' => $this->from('tasting'),
                'palate' => $this->from('tasting'),
                'body' => $this->from('phrase'),
                'finish' => $this->from('tasting'),
                'ageing_potential' => $this->from('phrase'),
                'perceived_acidity' => $this->from('phrase'),
                'perceived_tannins' => $this->from('phrase'),
                'food_pairings' => $this->from('food_pairings'),
                'short_description' => $this->from('short_description'),
                'long_description' => $this->from('long_description'),
            ];
        }

        foreach ($this->markets as $market => [$depth, $own]) {
            if ($market === 'dach' || $market === 'austria') {
                continue;
            }

            $always = $market === 'default' || $market === 'germany';
            [$marketChance, $localeChance] = match (true) {
                $depth === 1 => [50, 10],
                $depth === 2 && in_array($market, ['nordics', 'latam', 'sea'], true) => [30, 5],
                default => [10, 2],
            };

            if ($always || mt_rand(1, 100) <= $marketChance) {
                $volume = self::any([375, 500, 750, 750, 750, 750, 750, 1500]);
                $values[self::marketKey($market)] = ['bottle_volume' => $volume, 'gross_weight' => (int) ($volume * 1.6) + mt_rand(300, 600)];
            }

            foreach ($own as $locale) {
                $exact = ($market === 'default' && $locale === 'en') || ($market === 'germany' && $locale === 'de');

                if ($locale === 'de-AT' || ! ($exact || (! $always && mt_rand(1, 100) <= $localeChance))) {
                    continue;
                }

                $values[self::marketLocaleKey($market, $locale)] = [
                    'bottle_type' => self::any(['glass', 'lightweight glass', 'magnum', 'half bottle']),
                    'bottle_shape' => self::any(['bordeaux', 'burgundy', 'alsace', 'champagne', 'rhone']),
                    'bottle_name' => $this->from('phrase')." {$locale}",
                    'bottle_closure' => self::any(['natural cork', 'screw cap', 'glass stopper', 'technical cork']),
                ];
            }
        }

        // 1–4 grape varieties whose percentages add up to 100.
        $varieties = array_values(array_unique(array_map(
            static fn (): int => mt_rand(1, self::GRAPES),
            range(1, (int) self::pick([1 => 40, 2 => 30, 3 => 20, 4 => 10])),
        )));
        $weights = array_map(static fn (): int => mt_rand(10, 60), $varieties);
        $left = 100.0;
        $grapes = [];

        foreach ($varieties as $i => $grape) {
            $share = $i === count($varieties) - 1 ? $left : round(100 * $weights[$i] / array_sum($weights), 2);
            $left -= $share;
            $grapes[] = [$grape, round($share, 2)];
        }

        // Media in the default market and Germany always (2 images, a
        // video and a file half the time each), in Europe 30% (images).
        $media = [];
        $collections = ['images', 'images', ...(mt_rand(1, 2) === 1 ? ['videos'] : []), ...(mt_rand(1, 2) === 1 ? ['files'] : [])];

        foreach (self::MEDIA_MARKETS as $m => $market) {
            $marketCollections = match ($market) {
                'europe' => mt_rand(1, 100) <= 30 ? ['images', 'images'] : [],
                default => $collections,
            };

            foreach (array_slice($marketCollections, 0, self::MEDIA_SLOTS) as $slot => $collection) {
                $mediaId = ($id - 1) * self::MEDIA_SLOTS * count(self::MEDIA_MARKETS) + $m * self::MEDIA_SLOTS + $slot + 1;
                $type = rtrim($collection, 's');
                $media[] = [[
                    'id' => $mediaId,
                    'type' => $type,
                    'disk' => 's3',
                    'path' => "wines/{$id}/{$market}/{$collection}/{$mediaId}.".match ($type) {
                        'image' => 'jpg', 'video' => 'mp4', default => 'pdf'
                    },
                    'mime_type' => match ($type) {
                        'image' => 'image/jpeg', 'video' => 'video/mp4', default => 'application/pdf'
                    },
                    'size' => mt_rand(100_000, 50_000_000),
                    'width' => $type === 'file' ? null : 1920,
                    'height' => $type === 'file' ? null : 1080,
                    'duration' => $type === 'video' ? mt_rand(10, 300) : null,
                    'created_at' => $date($created),
                    'updated_at' => $date($created),
                ], $collection, $slot, $market];
            }
        }

        return ['columns' => $columns, 'values' => $values, 'grapes' => $grapes, 'media' => $media];
    }

    /**
     * The baseline's columns: the non-dimensional ones and the values at
     * (default, en).
     *
     * @param  array{columns: array<string, mixed>, values: array<string, array<string, mixed>>}  $wine
     * @return array<string, mixed>
     */
    public static function baselineColumns(array $wine): array
    {
        return [
            ...$wine['columns'],
            ...$wine['values'][self::localeKey('en')],
            ...$wine['values'][self::marketKey('default')],
            ...$wine['values'][self::marketLocaleKey('default', 'en')],
        ];
    }

    /**
     * A brand's, grape variety's or place's names by locale: English
     * always, a few others.
     *
     * @return array<string, string> locale => name
     */
    public function names(string $kind, int $id, int $locales): array
    {
        mt_srand(crc32($kind) + $id);
        $name = $this->from('name');
        $names = ['en' => $name, 'de' => "{$name} (de)"];

        for ($i = 0; $i < $locales; $i++) {
            $locale = $this->extraLocales[mt_rand(0, count($this->extraLocales) - 1)];
            $names[$locale] = "{$name} ({$locale})";
        }

        return $names;
    }

    /**
     * Places: countries (ids 1–30), then regions, then appellations.
     */
    public function regionOf(int $appellation): int
    {
        return self::COUNTRIES + intdiv($appellation - 1, self::APPELLATIONS_PER_REGION) + 1;
    }

    public function appellationId(int $appellation): int
    {
        return self::COUNTRIES + self::COUNTRIES * self::REGIONS_PER_COUNTRY + $appellation;
    }

    public static function placeParent(int $id): ?int
    {
        $regions = self::COUNTRIES * self::REGIONS_PER_COUNTRY;

        return match (true) {
            $id <= self::COUNTRIES => null,
            $id <= self::COUNTRIES + $regions => intdiv($id - self::COUNTRIES - 1, self::REGIONS_PER_COUNTRY) + 1,
            default => self::COUNTRIES + intdiv($id - self::COUNTRIES - $regions - 1, self::APPELLATIONS_PER_REGION) + 1,
        };
    }

    private function from(string $pool): string
    {
        return $this->pools[$pool][mt_rand(0, self::POOL_SIZE - 1)];
    }

    /**
     * @template T
     *
     * @param  list<T>  $values
     * @return T
     */
    private static function any(array $values): mixed
    {
        return $values[mt_rand(0, count($values) - 1)];
    }

    /**
     * @param  array<array-key, int>  $weights  value => percent
     */
    private static function pick(array $weights): int|string
    {
        $roll = mt_rand(1, 100);

        foreach ($weights as $value => $weight) {
            if (($roll -= $weight) <= 0) {
                return $value;
            }
        }

        return array_key_last($weights);
    }

    private static function text(int $min, int $max): string
    {
        $length = mt_rand($min, $max);
        $text = '';

        while (strlen($text) < $length) {
            $sentence = ucfirst(self::any(self::WORDS));

            for ($words = mt_rand(6, 14); $words > 0; $words--) {
                $sentence .= ' '.self::any(self::WORDS);
            }

            $text .= ($text === '' ? '' : ' ').$sentence.'.';
        }

        return rtrim(substr($text, 0, $length)).'.';
    }

    private static function name(int $min, int $max): string
    {
        $name = self::any(self::NAME_WORDS);

        while (strlen($name) < $min) {
            $name .= ' '.self::any(self::NAME_WORDS);
        }

        return substr($name, 0, $max);
    }
}
