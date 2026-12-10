<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Tests;

use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Orchestra\Testbench\TestCase as Orchestra;
use RuntimeException;
use Tipi\ContentDimensions\Config\ContentDimensionsConfig;
use Tipi\ContentDimensions\Config\PolymorphicConfig;
use Tipi\ContentDimensions\Config\SharedTableConfig;
use Tipi\ContentDimensions\Config\VariantsConfig;
use Tipi\ContentDimensions\ContentDimensionsServiceProvider;
use Tipi\ContentDimensions\DimensionRegistry;
use Tipi\ContentDimensions\Tests\Fixtures\Dimensions\LocaleDimension;
use Tipi\ContentDimensions\Tests\Fixtures\Dimensions\MarketDimension;
use Tipi\DbSchema\Config\DefaultsConfig;
use Tipi\DbSchema\Config\PathsConfig;
use Tipi\DbSchema\Config\SchemaConfig;
use Tipi\DbSchema\DbSchemaServiceProvider;
use Tipi\DbSchema\History\HistoryRepository;
use Tipi\DbSchema\SchemaManager;
use Tipi\DbSchema\SchemaRegistry;
use Tipi\DbSchema\Snapshots\SnapshotRepository;

/**
 * Every test starts with two in-memory dimensions: market (germany → eu →
 * europe → default; russia, usa → default) and locale (de, ka → en), with
 * the fallback order [market, locale]. Each is a singleton, so tests set
 * its current value with useMarket() and useLocale().
 *
 * Every test starts from empty databases with the fixture tables, created
 * with the schema builder (see createTables()), and the package's shared
 * table, from migrations that DB Schema generates (schema:generate) from
 * the package schema, as an application does. The engine is in-memory
 * SQLite unless CONTENT_DIMENSIONS_TEST_DB says otherwise (see
 * databaseDriver()).
 */
abstract class TestCase extends Orchestra
{
    public const array ENGINES = ['sqlite', 'mysql', 'pgsql'];

    /**
     * Generated migration directories, by engine and configuration.
     *
     * @var array<string, string>
     */
    private static array $generated = [];

    /**
     * Connections close when the application is garbage collected, which
     * may be many tests later: a server's connection limit (PostgreSQL's
     * 100) would run out. Close them with the test.
     */
    protected function tearDown(): void
    {
        if ($this->app !== null) {
            foreach (['testing', 'secondary'] as $connection) {
                $this->app['db']->disconnect($connection);
            }
        }

        parent::tearDown();
    }

    protected function getPackageProviders($app): array
    {
        return [DbSchemaServiceProvider::class, ContentDimensionsServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app->singleton(MarketDimension::class);
        $app->singleton(LocaleDimension::class);

        $app['config']->set('tipi.content-dimensions.dimensions', [MarketDimension::class, LocaleDimension::class]);
        $app['config']->set('tipi.content-dimensions.fallback_order', ['market', 'locale']);
        $app['config']->set('tipi.db-schema.discover', []);

        $app['config']->set('database.default', 'testing');
        $app['config']->set('database.connections.testing', self::connection('testing'));
        $app['config']->set('database.connections.secondary', self::connection('secondary'));
    }

    /**
     * The engine of the test run: "sqlite" (in memory) when
     * CONTENT_DIMENSIONS_TEST_DB is not set, "mysql" or "pgsql". Any other
     * value fails, so a typo can't fall back to SQLite. Servers are
     * configured with CONTENT_DIMENSIONS_TEST_DB_HOST, _PORT, _DATABASE,
     * _USERNAME and _PASSWORD; the "secondary" connection uses
     * "{database}_secondary".
     */
    public static function databaseDriver(): string
    {
        $driver = getenv('CONTENT_DIMENSIONS_TEST_DB');

        if ($driver === false) {
            return 'sqlite';
        }

        if (! in_array($driver, self::ENGINES, true)) {
            throw new RuntimeException("CONTENT_DIMENSIONS_TEST_DB must be sqlite, mysql or pgsql, [{$driver}] given.");
        }

        return $driver;
    }

    /**
     * @return array<string, mixed>
     */
    public static function connection(string $name = 'testing'): array
    {
        $driver = self::databaseDriver();

        if ($driver === 'sqlite') {
            return ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true];
        }

        $database = getenv('CONTENT_DIMENSIONS_TEST_DB_DATABASE') ?: 'tipi_content_dimensions';

        return [
            'driver' => $driver,
            'host' => getenv('CONTENT_DIMENSIONS_TEST_DB_HOST') ?: '127.0.0.1',
            'port' => getenv('CONTENT_DIMENSIONS_TEST_DB_PORT') ?: ($driver === 'pgsql' ? '5432' : '3306'),
            'database' => $name === 'secondary' ? "{$database}_secondary" : $database,
            'username' => getenv('CONTENT_DIMENSIONS_TEST_DB_USERNAME') ?: ($driver === 'pgsql' ? 'postgres' : 'root'),
            'password' => getenv('CONTENT_DIMENSIONS_TEST_DB_PASSWORD') ?: '',
            'charset' => $driver === 'pgsql' ? 'utf8' : 'utf8mb4',
            'collation' => $driver === 'pgsql' ? null : 'utf8mb4_unicode_ci',
            'prefix' => '',
            'search_path' => 'public',
            'strict' => true,
        ];
    }

    /**
     * Servers keep their tables between tests: start from empty databases.
     */
    protected function defineDatabaseMigrations(): void
    {
        if (self::databaseDriver() !== 'sqlite') {
            foreach (['testing', 'secondary'] as $connection) {
                Schema::connection($connection)->dropAllTables();
            }
        }

        $this->createTables();
    }

    /**
     * The fixture tables and the package's shared table (integer owner
     * keys), on the default connection:
     *
     * - wines, soft_wines, untimed_wines with *_dimensional_values tables
     *   (table storage; wines' rows have a foreign key);
     * - json_wines, soft_json_wines, untimed_json_wines (JSON storage;
     *   json_wines with jsonb columns on PostgreSQL);
     * - shared_wines, soft_shared_wines, untimed_shared_wines, and
     *   uuid_shared_wines, ulid_shared_wines (shared storage).
     */
    public function createTables(): void
    {
        foreach (['wines', 'soft_wines', 'untimed_wines', 'json_wines', 'soft_json_wines', 'untimed_json_wines', 'shared_wines', 'soft_shared_wines', 'untimed_shared_wines'] as $name) {
            Schema::create($name, static function (Blueprint $table) use ($name): void {
                $table->id();
                $table->string('title')->nullable();
                $table->decimal('abv', 4, 1)->nullable();

                if (str_contains($name, 'json')) {
                    // PostgreSQL: json_wines uses jsonb, as the README recommends
                    // (several times faster to query); the other JSON tables
                    // keep json, so both column types are tested.
                    $type = $name === 'json_wines' && self::databaseDriver() === 'pgsql' ? 'jsonb' : 'json';

                    foreach (['name', 'bottle_name', 'back_label', 'volume', 'bottle', 'importer_id', 'sponsor_type', 'sponsor_id'] as $column) {
                        $table->{$type}($column)->nullable();
                    }
                }

                if (str_starts_with($name, 'soft_')) {
                    $table->softDeletes();
                }

                if (! str_starts_with($name, 'untimed_')) {
                    $table->timestamps();
                }
            });
        }

        foreach (['uuid_shared_wines' => 'uuid', 'ulid_shared_wines' => 'ulid'] as $name => $key) {
            Schema::create($name, static function (Blueprint $table) use ($key): void {
                $table->{$key}('id')->primary();
                $table->decimal('abv', 4, 1)->nullable();
                $table->timestamps();
            });
        }

        foreach (['wines' => true, 'soft_wines' => false, 'untimed_wines' => false] as $table => $foreignKey) {
            $owner = substr($table, 0, -1).'_id';

            Schema::create(substr($table, 0, -1).'_dimensional_values', static function (Blueprint $values) use ($table, $owner, $foreignKey): void {
                $values->id();
                $foreignKey ? $values->foreignId($owner)->constrained($table) : $values->unsignedBigInteger($owner);
                $values->string('coordinate', 191);
                $values->string('name')->nullable();
                $values->string('bottle_name')->nullable();
                $values->text('back_label')->nullable();
                $values->unsignedInteger('volume')->nullable();
                $values->json('bottle')->nullable();
                $values->unsignedBigInteger('importer_id')->nullable();
                $values->string('sponsor_type')->nullable();
                $values->string('sponsor_id', 26)->nullable();
                $values->timestamps();
                $values->unique([$owner, 'coordinate'], "{$owner}_coordinate_unique");
            });
        }

        // The related tables of BaseWine's other dimensional relations.
        Schema::create('importers', static function (Blueprint $table): void {
            $table->id();
            $table->string('name');
        });

        Schema::create('prices', static function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('wine_id');
            $table->string('coordinate', 191);
            $table->unsignedInteger('amount');
            $table->index(['wine_id', 'coordinate']);
        });

        Schema::create('labels', static function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('wine_id');
            $table->string('coordinate', 191);
            $table->string('text');
        });

        Schema::create('notes', static function (Blueprint $table): void {
            $table->id();
            $table->string('noteable_type');
            $table->unsignedBigInteger('noteable_id');
            $table->string('coordinate', 191);
            $table->string('body');
        });

        Schema::create('batches', static function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('wine_id');
            $table->string('coordinate', 191)->nullable();
        });

        Schema::create('bottlings', static function (Blueprint $table): void {
            $table->id();
            $table->foreignId('batch_id');
            $table->string('coordinate', 191)->nullable();
            $table->string('label');
        });

        Schema::create('tags', static function (Blueprint $table): void {
            $table->id();
            $table->string('name');
        });

        Schema::create('taggables', static function (Blueprint $table): void {
            $table->foreignId('tag_id')->nullable();
            $table->string('taggable_type');
            $table->unsignedBigInteger('taggable_id');
            $table->string('coordinate', 191);
        });

        // Media, and each wine table's market-dimensional pivot (BaseWine::media()).
        Schema::create('media', static function (Blueprint $table): void {
            $table->id();
            $table->string('path');
        });

        $pivots = [
            'wines' => 'int', 'soft_wines' => 'int', 'untimed_wines' => 'int',
            'json_wines' => 'int', 'soft_json_wines' => 'int', 'untimed_json_wines' => 'int',
            'shared_wines' => 'int', 'soft_shared_wines' => 'int', 'untimed_shared_wines' => 'int',
            'uuid_shared_wines' => 'uuid', 'ulid_shared_wines' => 'ulid',
        ];

        foreach ($pivots as $owner => $key) {
            Schema::create("{$owner}_media", static function (Blueprint $table) use ($owner, $key): void {
                match ($key) {
                    'uuid' => $table->uuid('wine_id'),
                    'ulid' => $table->ulid('wine_id'),
                    default => $table->unsignedBigInteger('wine_id'),
                };
                // Nullable: empty markers (withEmptyMarkers()).
                $table->foreignId('media_id')->nullable();
                $table->string('coordinate', 191);
                $table->string('collection', 16)->nullable();
                $table->unsignedInteger('position')->default(0);
                $table->unique(['wine_id', 'coordinate', 'collection', 'media_id'], "{$owner}_media_unique");
            });
        }

        $this->migrate($this->generateMigrations());
    }

    /**
     * Generate the shared table's migration with schema:generate, as an
     * application does, into a new directory (once per process, engine and
     * options).
     *
     * @param  array<string, mixed>  $options  Options below tipi.content-dimensions, by dotted key.
     * @return string The directory holding the generated migrations.
     */
    public function generateMigrations(array $options = []): string
    {
        $key = self::databaseDriver().':'.json_encode($options, JSON_THROW_ON_ERROR);

        if (isset(self::$generated[$key])) {
            return self::$generated[$key];
        }

        $directory = self::temporaryDirectory();
        $saved = [
            'tipi.content-dimensions' => config('tipi.content-dimensions'),
            'tipi.db-schema' => config('tipi.db-schema'),
        ];

        config()->set('tipi.db-schema.paths', [
            'snapshots' => "{$directory}/schemas",
            'migrations' => "{$directory}/migrations",
            'lock' => "{$directory}/schema-generate.lock",
        ]);
        File::ensureDirectoryExists("{$directory}/migrations");

        foreach (['shared.register_schema' => true, ...$options] as $option => $value) {
            config()->set("tipi.content-dimensions.{$option}", $value);
        }

        $this->forgetConfiguration();

        $this->artisan('schema:generate', ['--no-interaction' => true])->assertSuccessful();

        config()->set($saved);
        $this->forgetConfiguration();

        return self::$generated[$key] = "{$directory}/migrations";
    }

    /**
     * Run generated migrations.
     */
    public function migrate(string $directory): void
    {
        $this->artisan('migrate', ['--path' => $directory, '--realpath' => true, '--force' => true])->assertSuccessful();
    }

    /**
     * Replace the shared table by one generated for other options (another
     * key type), and use those options.
     *
     * @param  array<string, mixed>  $options
     */
    public function recreateSharedTable(array $options): void
    {
        Schema::dropIfExists('dimensional_values');
        Schema::dropIfExists('migrations');

        $this->migrate($this->generateMigrations($options));
        $this->configureDimensions($options);
    }

    /**
     * Configure variants (variantsConfig()) and create their tables with
     * schema:generate, as an application does.
     *
     * @param  array<string, mixed>  $options  More options below tipi.content-dimensions.
     */
    public function useVariants(array $options = []): void
    {
        $options = [...variantsConfig(), ...$options];

        Schema::dropIfExists('dimensional_values');
        Schema::dropIfExists('migrations');

        $this->migrate($this->generateMigrations($options));
        $this->configureDimensions($options);
    }

    /**
     * A new directory below this process's temporary directory, which is
     * removed when the process ends.
     */
    public static function temporaryDirectory(): string
    {
        static $root = null;

        if ($root === null) {
            $pid = getmypid();
            $root = sys_get_temp_dir()."/tipi-content-dimensions-tests-{$pid}-".bin2hex(random_bytes(4));
            register_shutdown_function(static function () use ($root, $pid): void {
                // Forked children (concurrency tests) leave the directory to their parent.
                if (getmypid() === $pid) {
                    (new Filesystem)->deleteDirectory($root);
                }
            });
        }

        $directory = $root.'/'.bin2hex(random_bytes(6));

        File::ensureDirectoryExists($directory);

        return $directory;
    }

    /**
     * Change the configuration (dotted keys below tipi.content-dimensions)
     * and rebuild every service that caches it.
     *
     * @param  array<string, mixed>  $config
     */
    public function configureDimensions(array $config): void
    {
        foreach ($config as $key => $value) {
            config()->set("tipi.content-dimensions.{$key}", $value);
        }

        $this->forgetConfiguration();
    }

    private function forgetConfiguration(): void
    {
        foreach ([
            ContentDimensionsConfig::class, SharedTableConfig::class, PolymorphicConfig::class, VariantsConfig::class, DimensionRegistry::class,
            SchemaConfig::class, PathsConfig::class, DefaultsConfig::class, SchemaRegistry::class,
            SchemaManager::class, SnapshotRepository::class, HistoryRepository::class,
        ] as $abstract) {
            $this->app->forgetInstance($abstract);
        }

        $this->app->forgetScopedInstances();

        // DB Schema's services and Artisan's command instances live for the
        // process (each "php artisan" run starts fresh); a change of the
        // configuration starts them again.
        $this->app->make(ConsoleKernel::class)->setArtisan(null);

        Facade::clearResolvedInstances();
    }
}
