<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Tests;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Schema;
use Orchestra\Testbench\TestCase as Orchestra;
use Tipi\ContentDimensions\Config\ContentDimensionsConfig;
use Tipi\ContentDimensions\ContentDimensionsServiceProvider;
use Tipi\ContentDimensions\DimensionRegistry;
use Tipi\ContentDimensions\Tests\Fixtures\Dimensions\LocaleDimension;
use Tipi\ContentDimensions\Tests\Fixtures\Dimensions\MarketDimension;

/**
 * Every test starts with two in-memory dimensions: market (germany → eu →
 * europe → default; russia, usa → default) and locale (de, ka → en), with
 * the fallback order [market, locale]. Each is a singleton, so tests set
 * its current value with useMarket() and useLocale().
 *
 * The database is in-memory SQLite with the fixture tables: wines (rows
 * with a foreign key), soft_wines and untimed_wines, each with its
 * *_dimensional_values table.
 */
abstract class TestCase extends Orchestra
{
    protected function getPackageProviders($app): array
    {
        return [ContentDimensionsServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app->singleton(MarketDimension::class);
        $app->singleton(LocaleDimension::class);

        $app['config']->set('tipi.content-dimensions.dimensions', [MarketDimension::class, LocaleDimension::class]);
        $app['config']->set('tipi.content-dimensions.fallback_order', ['market', 'locale']);

        $app['config']->set('database.default', 'testing');
        $app['config']->set('database.connections.testing', self::connection());
        $app['config']->set('database.connections.secondary', self::connection());
    }

    /**
     * @return array<string, mixed>
     */
    public static function connection(): array
    {
        return ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true];
    }

    protected function defineDatabaseMigrations(): void
    {
        self::createTables();
    }

    /**
     * The fixture tables, on the default connection.
     */
    public static function createTables(): void
    {
        foreach (['wines' => true, 'soft_wines' => false, 'untimed_wines' => false] as $table => $foreignKey) {
            Schema::create($table, static function (Blueprint $table): void {
                $table->id();
                $table->decimal('abv', 4, 1)->nullable();

                if ($table->getTable() === 'soft_wines') {
                    $table->softDeletes();
                }

                if ($table->getTable() !== 'untimed_wines') {
                    $table->timestamps();
                }
            });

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
                $values->timestamps();
                $values->unique([$owner, 'coordinate']);
            });
        }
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

        $this->app->forgetInstance(ContentDimensionsConfig::class);
        $this->app->forgetScopedInstances();
        $this->app->forgetInstance(DimensionRegistry::class);
        Facade::clearResolvedInstances();
    }
}
