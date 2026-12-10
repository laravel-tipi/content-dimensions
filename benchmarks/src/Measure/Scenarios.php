<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Benchmarks\Measure;

use Tipi\ContentDimensions\Benchmarks\Database\Generator;

/**
 * The requests a run measures. Reads run in three contexts:
 *
 * - A: default market, English: one candidate per attribute;
 * - B: Germany, German: every value stored at the context, no fallback;
 * - C: Austria, Austrian German: every value falls back.
 *
 * Writes run in context B. Each run of a request differs (another page,
 * another wine), the same in every case.
 */
final class Scenarios
{
    public const array CONTEXTS = [
        'A' => ['market' => 'default', 'locale' => 'en'],
        'B' => ['market' => 'germany', 'locale' => 'de'],
        'C' => ['market' => 'austria', 'locale' => 'de-AT'],
    ];

    /**
     * @var list<int> wines that exist and are not soft deleted, in a fixed spread over the catalog
     */
    private array $live = [];

    /**
     * @var list<int> ids the "delete" request deleted, for "restore"
     */
    public array $deleted = [];

    private int $created = 0;

    public function __construct(private readonly int $wines, private readonly float $scale = 1.0)
    {
        $generator = new Generator;

        // 2,000 wines spread over the catalog, never the same one twice
        // in a request kind.
        $step = max(1, intdiv($wines, 2003));

        for ($id = 7; $id <= $wines && count($this->live) < 2000; $id += $step) {
            if ($generator->wine($id)['columns']['deleted_at'] === null) {
                $this->live[] = $id;
            }
        }
    }

    /**
     * @return list<array{name: string, group: string, method: string, path: string|\Closure, query: \Closure, payload: ?\Closure, runs: int, budget: float, contexts: list<string>}>
     */
    public function requests(): array
    {
        $page = static fn (int $run): int => 1 + ($run % 20);
        $requests = [];

        foreach (['flat', 'dimensional', 'search', 'complex'] as $variant) {
            $heavy = in_array($variant, ['search', 'complex'], true);

            foreach ([false, true] as $eager) {
                $requests[] = $this->read(
                    "list {$variant} ".($eager ? 'eager' : 'lazy'),
                    'listing 100',
                    '/wines',
                    static fn (int $run): array => ['variant' => $variant, 'eager' => (int) $eager, 'page' => $page($run), 'country' => 1 + ($run % Generator::COUNTRIES)],
                    $heavy ? 7 : 25,
                    $heavy ? 90 : 60,
                );
            }
        }

        $requests[] = $this->read('api 100', 'listing 100', '/api/wines', static fn (int $run): array => ['page' => $page($run)], 25, 60);
        $requests[] = $this->read('show', 'single wine', fn (int $run): string => '/wines/'.$this->wine('show', $run), static fn (): array => [], 50, 45);
        $requests[] = $this->read('show 3 locales', 'single wine', fn (int $run): string => '/wines/'.$this->wine('locales', $run).'/locales', static fn (): array => [], 50, 45);
        $requests[] = $this->read('report brands', 'heavy', '/reports/brands', static fn (): array => [], 5, 90);
        $requests[] = $this->read('deep page', 'heavy', '/wines/deep', fn (): array => ['offset' => intdiv($this->wines, 2)], 5, 90);
        $requests[] = $this->read('export 10k', 'heavy', '/wines/export', fn (): array => ['wines' => min(10_000, $this->wines)], 5, 120);

        $requests[] = $this->write('create', 'POST', '/wines', fn (int $run): array => $this->newWine(), 30);
        $requests[] = $this->write('import 100', 'POST', '/wines/import', fn (int $run): array => ['wines' => array_map(fn (): array => $this->newWine(), range(1, 100))], 5);
        $requests[] = $this->write('update', 'PUT', fn (int $run): string => '/wines/'.$this->wine('update', $run), fn (int $run): array => $this->update($run), 30);
        $requests[] = $this->write('edit content', 'PUT', fn (int $run): string => '/wines/'.$this->wine('content', $run).'/content', fn (int $run): array => ['content' => $this->content(['en', 'de', 'fr', 'it', 'es'], ['default' => 'en', 'germany' => 'de', 'france' => 'fr'], $run)], 30);
        $requests[] = $this->write('delete', 'DELETE', function (int $run): string {
            $id = $this->wine('delete', $run);
            $this->deleted[] = $id;

            return "/wines/{$id}";
        }, static fn (): array => [], 30);
        $requests[] = $this->write('restore', 'POST', fn (int $run): string => '/wines/'.(array_shift($this->deleted) ?? 0).'/restore', static fn (): array => [], 30);
        $requests[] = $this->write('force delete', 'DELETE', fn (int $run): string => '/wines/'.$this->wine('force', $run).'/force', static fn (): array => [], 30);

        return $requests;
    }

    /**
     * A wine for a request kind and run: each kind its own wines.
     */
    private function wine(string $kind, int $run): int
    {
        $offset = ['show' => 0, 'locales' => 300, 'update' => 600, 'content' => 900, 'delete' => 1200, 'force' => 1600][$kind];

        return $this->live[($offset + $run + 1) % count($this->live)];
    }

    private function read(string $name, string $group, string|\Closure $path, \Closure $query, int $runs, float $budget): array
    {
        return [
            'name' => $name, 'group' => $group, 'method' => 'GET', 'path' => $path, 'query' => $query, 'payload' => null,
            'runs' => max(3, (int) round($runs * $this->scale)), 'budget' => $budget * $this->scale, 'contexts' => array_keys(self::CONTEXTS),
        ];
    }

    private function write(string $name, string $method, string|\Closure $path, \Closure $payload, int $runs): array
    {
        return [
            'name' => $name, 'group' => 'write', 'method' => $method, 'path' => $path, 'query' => static fn (): array => [], 'payload' => $payload,
            'runs' => max(3, (int) round($runs * $this->scale)), 'budget' => 60 * $this->scale, 'contexts' => ['B'],
        ];
    }

    /**
     * A new wine as the create form posts it: content in English, German
     * and French, the default market and Germany.
     *
     * @return array<string, mixed>
     */
    private function newWine(): array
    {
        $n = ++$this->created;

        return [
            'wine' => [
                'title' => "New wine {$n}", 'slug' => "new-wine-{$n}-".getmypid(), 'status' => 'draft', 'colour' => 'red', 'sweetness' => 'dry',
                'wine_style' => 'still', 'vinification_method' => 'traditional', 'fermentation_method' => 'oak vat',
                'maturation_method' => 'barrel', 'maturation_vessel' => 'barrique', 'harvest_notes' => self::text($n, 220),
                'vintage' => 2020, 'abv_min' => 13, 'abv_max' => 14, 'serving_temperature_min' => 14, 'serving_temperature_max' => 16,
                'sort_order' => $n, 'is_featured' => '0', 'brand_id' => 1 + $n % Generator::BRANDS,
                'region_id' => Generator::COUNTRIES + 1, 'region_of_appellation_id' => Generator::COUNTRIES * (1 + Generator::REGIONS_PER_COUNTRY) + 1,
            ],
            'content' => $this->content(['en', 'de', 'fr'], ['default' => 'en', 'germany' => 'de'], $n),
            'grapes' => [['id' => 1 + $n % Generator::GRAPES, 'percentage' => '60'], ['id' => 1 + ($n + 7) % Generator::GRAPES, 'percentage' => '40']],
            'media' => [
                ['type' => 'image', 'path' => "new/{$n}/1.jpg", 'mime_type' => 'image/jpeg', 'size' => '250000'],
                ['type' => 'image', 'path' => "new/{$n}/2.jpg", 'mime_type' => 'image/jpeg', 'size' => '310000'],
            ],
        ];
    }

    /**
     * The edit form of the current context.
     *
     * @return array<string, mixed>
     */
    private function update(int $run): array
    {
        return [
            'title' => "Edited title {$run}", 'status' => 'published', 'name' => "Edited name {$run}",
            'short_description' => self::text($run, 200), 'bottle_volume' => '750', 'bottle_name' => "Edited bottle {$run}",
        ];
    }

    /**
     * Content for locales, markets, and (market, locale) bottles.
     *
     * @param  list<string>  $locales
     * @param  array<string, string>  $markets  market => its locale for the bottle
     * @return array<string, mixed>
     */
    private function content(array $locales, array $markets, int $n): array
    {
        $content = [];

        foreach ($locales as $i => $locale) {
            $content['locale'][$locale] = [
                'name' => "Wine {$n} {$locale}", 'oak_details' => self::text($n + $i, 100), 'winemakers_notes' => self::text($n + $i, 300),
                'eye' => self::text($n + $i, 140), 'nose' => self::text($n + $i + 1, 140), 'palate' => self::text($n + $i + 2, 140),
                'body' => 'medium-bodied', 'finish' => self::text($n + $i + 3, 140), 'ageing_potential' => '10 years',
                'perceived_acidity' => 'fresh', 'perceived_tannins' => 'fine-grained', 'food_pairings' => self::text($n + $i, 90),
                'short_description' => self::text($n + $i, 200), 'long_description' => self::text($n + $i, 1100),
            ];
        }

        foreach ($markets as $market => $locale) {
            $content['market'][$market] = ['bottle_volume' => '750', 'gross_weight' => '1450'];
            $content['bottle'][$market][$locale] = ['bottle_type' => 'glass', 'bottle_shape' => 'bordeaux', 'bottle_name' => "Bottle {$n} {$locale}", 'bottle_closure' => 'natural cork'];
        }

        return $content;
    }

    private static function text(int $seed, int $length): string
    {
        $words = ['ripe', 'cherry', 'plum', 'cedar', 'tobacco', 'silky', 'tannins', 'fresh', 'acidity', 'long', 'finish', 'notes', 'of', 'and', 'with'];
        $text = '';

        for ($i = $seed; strlen($text) < $length; $i++) {
            $text .= $words[($i * 7) % count($words)].' ';
        }

        return ucfirst(rtrim(substr($text, 0, $length))).'.';
    }
}
