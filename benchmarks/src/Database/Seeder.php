<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Benchmarks\Database;

use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use RuntimeException;
use Tipi\ContentDimensions\Benchmarks\BenchCase;
use Tipi\ContentDimensions\Benchmarks\Session;
use Tipi\ContentDimensions\Benchmarks\WineAttributes;
use Tipi\ContentDimensions\Variants\Materializer;

/**
 * Inserts the catalog directly (not through models, not timed): the same
 * data for every case, stored as the case stores it. Wines are inserted
 * by parallel workers on servers (one process on SQLite), in batches of
 * one transaction each.
 */
final class Seeder
{
    /**
     * Stop when the disk holding the data has less free space.
     */
    private const int MIN_FREE_BYTES = 8 * 1024 ** 3;

    private const int WINES_PER_BATCH = 500;

    private Generator $generator;

    /**
     * @var array<string, list<array<string, mixed>>> table => rows waiting for insert
     */
    private array $pending = [];

    public function __construct(
        private readonly DatabaseManager $db,
        private readonly BenchCase $case,
        private readonly string $diskPath,
    ) {
        $this->generator = new Generator;
    }

    public function seed(int $wines, int $workers, ?Closure $progress = null): void
    {
        $this->seedApplication();
        $this->seedCatalog();
        $workers = $this->connection()->getDriverName() === 'sqlite' ? 1 : $workers;
        $this->seedWines($wines, $workers, $progress);
        $this->resetSequences();

        if ($this->case->hasVariants()) {
            $this->materializeVariants($wines, $workers, $progress);
        }
    }

    /**
     * The variants case: the package's materializer computes every model's
     * variants from the stored values, as content-dimensions:rebuild does,
     * by parallel workers for the wines.
     */
    private function materializeVariants(int $wines, int $workers, ?Closure $progress): void
    {
        $materializer = app(Materializer::class);
        $rows = $this->case->storage() === BenchCase::Table;
        $rebuild = static function (string $class, int $from, int $to) use ($materializer, $rows): void {
            $class::query()->withoutGlobalScopes()->whereBetween('id', [$from, $to])
                ->when($rows, static fn ($query) => $query->with('dimensionalValues'))
                ->chunkById(500, static fn ($models) => $materializer->rebuild($models->all()));
        };

        foreach (['Brand', 'GrapeVariety', 'Place'] as $name) {
            $rebuild($this->case->model($name), 1, PHP_INT_MAX);
        }

        $this->connection()->disconnect();
        $batch = 20_000;
        $batches = (int) ceil($wines / $batch);
        $children = [];

        for ($worker = 0; $worker < $workers; $worker++) {
            $pid = $workers === 1 ? 0 : pcntl_fork();

            if ($pid === -1) {
                throw new RuntimeException('Could not fork a materializing worker.');
            }

            if ($pid === 0) {
                try {
                    for ($i = $worker; $i < $batches; $i += $workers) {
                        $from = $i * $batch + 1;
                        $to = min($wines, $from + $batch - 1);
                        $rebuild($this->case->model('Wine'), $from, $to);

                        if ($progress !== null) {
                            fwrite(STDOUT, sprintf("  … variants of wines %d to %d\n", $from, $to));
                        }
                    }
                } catch (\Throwable $e) {
                    if ($workers === 1) {
                        throw $e;
                    }

                    fwrite(STDERR, "Worker {$worker}: {$e->getMessage()}\n");
                    exit(1);
                }

                if ($workers === 1) {
                    break;
                }

                $this->connection()->disconnect();
                exit(0);
            }

            $children[] = $pid;
        }

        $failed = false;

        foreach ($children as $child) {
            pcntl_waitpid($child, $status);
            $failed = $failed || ! pcntl_wifexited($status) || pcntl_wexitstatus($status) !== 0;
        }

        if ($failed) {
            throw new RuntimeException('A materializing worker failed.');
        }
    }

    private function seedApplication(): void
    {
        $now = '2025-01-01 00:00:00';
        // bcrypt of "password"
        $password = '$2y$12$Tq.lG3dw1hl5YxD/lU1Q0.0Bm2D9N3h.F3V3n7/ZoS0R1bUB2a9hy';

        for ($id = 1; $id <= Generator::USERS; $id++) {
            $this->add('users', ['id' => $id, 'name' => "User {$id}", 'email' => "user{$id}@example.test", 'password' => $password, 'created_at' => $now, 'updated_at' => $now]);
        }

        $roles = ['admin', 'editor', 'translator', 'publisher', 'viewer'];
        $permissions = [
            'wines.view', 'wines.create', 'wines.update', 'wines.delete', 'wines.restore', 'wines.force-delete',
            'wines.publish', 'wines.approve', 'wines.archive', 'wines.import', 'wines.export', 'wines.translate',
            'brands.view', 'brands.update', 'places.view', 'places.update', 'media.view', 'media.upload',
            'reports.view', 'settings.update',
        ];

        foreach ($roles as $i => $role) {
            $this->add('roles', ['id' => $i + 1, 'name' => $role, 'created_at' => $now, 'updated_at' => $now]);
        }

        foreach ($permissions as $i => $permission) {
            $this->add('permissions', ['id' => $i + 1, 'name' => $permission, 'created_at' => $now, 'updated_at' => $now]);

            // admin: everything; the others: a share.
            foreach ($roles as $r => $role) {
                if ($r === 0 || ($i + $r) % 3 === 0) {
                    $this->add('permission_role', ['permission_id' => $i + 1, 'role_id' => $r + 1]);
                }
            }
        }

        for ($user = 1; $user <= Generator::USERS; $user++) {
            $this->add('role_user', ['role_id' => $user === Session::USER_ID ? 1 : ($user % 5) + 1, 'user_id' => $user]);
        }

        for ($i = 1; $i <= 30; $i++) {
            $this->add('settings', ['key' => "setting.{$i}", 'value' => json_encode(['enabled' => $i % 2 === 0, 'limit' => $i * 10, 'label' => "Setting {$i}"]), 'created_at' => $now, 'updated_at' => $now]);
        }

        $this->add('sessions', Session::row());

        $this->flush();
    }

    /**
     * Brands, grape varieties and places, with names in English, German
     * and a few other locales.
     */
    private function seedCatalog(): void
    {
        $now = '2025-01-01 00:00:00';
        $kinds = [
            ['brands', 'brand', Generator::BRANDS, 2],
            ['grape_varieties', 'grape_variety', Generator::GRAPES, 8],
            ['places', 'place', Generator::placeCount(), 4],
        ];

        foreach ($kinds as [$table, $owner, $count, $locales]) {
            for ($id = 1; $id <= $count; $id++) {
                $names = $this->generator->names($owner, $id, $locales);
                $row = ['id' => $id, 'created_at' => $now, 'updated_at' => $now];

                if ($table === 'places') {
                    $row['parent_id'] = Generator::placeParent($id);
                }

                $values = [];

                foreach ($names as $locale => $name) {
                    $values[Generator::localeKey($locale)] = ['name' => $name];
                }

                $this->addOwner($table, $owner, $row, $values, $now);
            }

            $this->flush();
        }
    }

    private function seedWines(int $wines, int $workers, ?Closure $progress): void
    {
        $batches = (int) ceil($wines / self::WINES_PER_BATCH);
        $children = [];

        $this->connection()->disconnect();

        for ($worker = 0; $worker < $workers; $worker++) {
            $pid = $workers === 1 ? 0 : pcntl_fork();

            if ($pid === -1) {
                throw new RuntimeException('Could not fork a seeding worker.');
            }

            if ($pid === 0) {
                try {
                    for ($batch = $worker; $batch < $batches; $batch += $workers) {
                        $this->ensureDiskSpace();

                        $from = $batch * self::WINES_PER_BATCH + 1;
                        $to = min($wines, $from + self::WINES_PER_BATCH - 1);

                        $this->connection()->transaction(function () use ($from, $to): void {
                            for ($id = $from; $id <= $to; $id++) {
                                $this->addWine($id);
                            }

                            $this->flush();
                        });

                        if ($progress !== null) {
                            $progress($to, $wines);
                        }
                    }
                } catch (\Throwable $e) {
                    if ($workers === 1) {
                        throw $e;
                    }

                    fwrite(STDERR, "Worker {$worker}: {$e->getMessage()}\n");
                    exit(1);
                }

                if ($workers === 1) {
                    break;
                }

                $this->connection()->disconnect();
                exit(0);
            }

            $children[] = $pid;
        }

        $failed = false;

        foreach ($children as $child) {
            pcntl_waitpid($child, $status);
            $failed = $failed || ! pcntl_wifexited($status) || pcntl_wexitstatus($status) !== 0;
        }

        if ($failed) {
            throw new RuntimeException('A seeding worker failed.');
        }
    }

    private function addWine(int $id): void
    {
        $wine = $this->generator->wine($id);
        $created = $wine['columns']['created_at'];

        if ($this->case === BenchCase::Baseline) {
            $this->add('wines', Generator::baselineColumns($wine));
        } else {
            $this->addOwner('wines', 'wine', $wine['columns'], $wine['values'], $created);
        }

        foreach ($wine['grapes'] as [$grape, $percentage]) {
            $this->add('grape_variety_wine', ['wine_id' => $id, 'grape_variety_id' => $grape, 'percentage' => $percentage]);
        }

        foreach ($wine['media'] as [$media, $collection, $order, $market]) {
            // The baseline has one set of media: the default market's.
            if ($this->case === BenchCase::Baseline && $market !== 'default') {
                continue;
            }

            $this->add('media', $media);
            $this->add('media_wine', [
                'wine_id' => $id,
                'media_id' => $media['id'],
                ...($this->case === BenchCase::Baseline ? [] : ['coordinate' => Generator::marketKey($market)]),
                'collection' => $collection,
                'sort_order' => $order,
            ]);
        }
    }

    /**
     * A model's row and its dimensional values, stored as the case stores
     * them.
     *
     * @param  array<string, mixed>  $row
     * @param  array<string, array<string, mixed>>  $values  coordinate key => attribute => value
     */
    private function addOwner(string $table, string $owner, array $row, array $values, string $timestamp): void
    {
        $id = $row['id'];

        switch ($this->case->storage()) {
            case BenchCase::Baseline:
                $this->add($table, [...$row, ...$values[Generator::localeKey('en')]]);

                return;

            case BenchCase::Json:
                $columns = [];

                foreach ($values as $coordinate => $attributes) {
                    foreach ($attributes as $attribute => $value) {
                        $columns[$attribute][$coordinate] = $value;
                    }
                }

                foreach ($this->dimensionalAttributes($table) as $attribute) {
                    $encoded = null;

                    if (isset($columns[$attribute])) {
                        ksort($columns[$attribute], SORT_STRING);
                        $encoded = json_encode($columns[$attribute], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
                    }

                    $row[$attribute] = $encoded;
                }

                $this->add($table, $row);

                return;

            case BenchCase::Table:
                $this->add($table, $row);
                $empty = array_fill_keys($this->dimensionalAttributes($table), null);

                foreach ($values as $coordinate => $attributes) {
                    $this->add("{$owner}_dimensional_values", [
                        "{$owner}_id" => $id,
                        'coordinate' => $coordinate,
                        ...$empty,
                        ...$attributes,
                        'created_at' => $timestamp,
                        'updated_at' => $timestamp,
                    ]);
                }

                return;

            case BenchCase::Shared:
                $this->add($table, $row);

                foreach ($values as $coordinate => $attributes) {
                    foreach ($attributes as $attribute => $value) {
                        $this->add('dimensional_values', [
                            'owner_type' => $owner,
                            'owner_id' => $id,
                            'attribute' => $attribute,
                            'coordinate' => $coordinate,
                            'value' => json_encode($value, JSON_THROW_ON_ERROR),
                            'created_at' => $timestamp,
                            'updated_at' => $timestamp,
                        ]);
                    }
                }
        }
    }

    /**
     * @return list<string>
     */
    private function dimensionalAttributes(string $table): array
    {
        return $table === 'wines' ? WineAttributes::dimensional() : ['name'];
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function add(string $table, array $row): void
    {
        $this->pending[$table][] = $row;
    }

    /**
     * Insert the pending rows, in as few statements as the driver's
     * placeholder limit allows. Parents first, so foreign keys hold.
     */
    private function flush(): void
    {
        $connection = $this->connection();
        $limit = $connection->getDriverName() === 'sqlite' ? 32_000 : 65_000;

        foreach ($this->pending as $table => $rows) {
            $columns = count($rows[0]);
            $chunk = max(1, intdiv($limit, $columns));

            foreach (array_chunk($rows, $chunk) as $batch) {
                $this->insert($connection, $table, $batch);
            }
        }

        $this->pending = [];
    }

    /**
     * One multi-row INSERT, without the query builder's per-row sorting.
     *
     * @param  list<array<string, mixed>>  $rows  rows with the same keys in the same order
     */
    private function insert(Connection $connection, string $table, array $rows): void
    {
        $grammar = $connection->getQueryGrammar();
        $columns = array_keys($rows[0]);
        $row = '('.implode(', ', array_fill(0, count($columns), '?')).')';
        $bindings = [];

        foreach ($rows as $values) {
            foreach ($values as $value) {
                $bindings[] = is_bool($value) ? (int) $value : $value;
            }
        }

        $connection->getPdo()
            ->prepare('insert into '.$grammar->wrapTable($table).' ('.$grammar->columnize($columns).') values '.implode(', ', array_fill(0, count($rows), $row)))
            ->execute($bindings);
    }

    /**
     * Rows were inserted with their ids: move PostgreSQL's sequences past
     * them (MySQL and SQLite do it themselves).
     */
    private function resetSequences(): void
    {
        $connection = $this->connection();

        if ($connection->getDriverName() !== 'pgsql') {
            return;
        }

        foreach (['users', 'roles', 'permissions', 'settings', 'brands', 'grape_varieties', 'places', 'wines', 'media'] as $table) {
            $connection->statement("select setval(pg_get_serial_sequence('{$table}', 'id'), coalesce((select max(id) from {$table}), 1))");
        }
    }

    private function ensureDiskSpace(): void
    {
        $free = disk_free_space($this->diskPath);

        if ($free !== false && $free < self::MIN_FREE_BYTES) {
            throw new RuntimeException(sprintf('Only %.1f GB free on [%s]: seeding stopped.', $free / 1024 ** 3, $this->diskPath));
        }
    }

    private function connection(): Connection
    {
        return $this->db->connection();
    }
}
