<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Foundation\CachesConfiguration;
use Illuminate\Database\DatabaseManager;
use Spatie\LaravelPackageTools\Package;
use Spatie\LaravelPackageTools\PackageServiceProvider;
use Tipi\ContentDimensions\Commands\PruneOrphanedValuesCommand;
use Tipi\ContentDimensions\Commands\RebuildVariantsCommand;
use Tipi\ContentDimensions\Commands\RenameDimensionValueCommand;
use Tipi\ContentDimensions\Commands\VariantStatusCommand;
use Tipi\ContentDimensions\Config\ContentDimensionsConfig;
use Tipi\ContentDimensions\Config\PolymorphicConfig;
use Tipi\ContentDimensions\Config\SharedTableConfig;
use Tipi\ContentDimensions\Config\VariantsConfig;
use Tipi\ContentDimensions\Exceptions\InvalidContentDimensionsConfigurationException;
use Tipi\ContentDimensions\Schemas\DimensionValueSchema;
use Tipi\ContentDimensions\Schemas\VariantStateSchema;
use Tipi\ContentDimensions\Variants\DimensionIds;
use Tipi\ContentDimensions\Variants\Materializer;
use Tipi\ContentDimensions\Variants\ModelVariants;
use Tipi\ContentDimensions\Variants\SchemaGenerator;
use Tipi\ContentDimensions\Variants\VariantLoader;
use Tipi\ContentDimensions\Variants\VariantRegistry;
use Tipi\ContentDimensions\Variants\VariantStates;
use Tipi\DbSchema\SchemaRegistry;

/**
 * Registers the package lazily: the configuration is validated, and the
 * dimensions are resolved, when they are first needed, and the shared
 * table's schema is registered only when a schema:* command resolves DB
 * Schema's registry.
 */
final class ContentDimensionsServiceProvider extends PackageServiceProvider
{
    public const string CONFIG = 'tipi.content-dimensions';

    /**
     * Option groups merged key by key with the package defaults.
     */
    private const array NESTED_GROUPS = ['shared', 'polymorphic', 'variants'];

    public function configurePackage(Package $package): void
    {
        $package
            ->name('content-dimensions')
            ->hasConfigFile('tipi/content-dimensions')
            ->hasCommands([RebuildVariantsCommand::class, VariantStatusCommand::class, RenameDimensionValueCommand::class, PruneOrphanedValuesCommand::class]);
    }

    public function packageRegistered(): void
    {
        $this->mergeNestedConfigGroups();
        $this->registerConfiguration();

        // Scoped: dimensions often read request-scoped services (the
        // current locale context, the current market), so the registry and
        // its dimension instances are rebuilt for every request and job.
        $this->app->scoped(DimensionRegistry::class);
        $this->app->scoped(VariantRegistry::class);
        $this->app->scoped(Materializer::class);
        $this->app->scoped(VariantLoader::class);
        $this->app->scoped(ModelVariants::class);
        $this->app->scoped(VariantStates::class, static fn (Application $app): VariantStates => new VariantStates(
            $app->make(VariantRegistry::class),
            $app->make(Materializer::class),
            $app->make(DimensionRegistry::class),
            $app->make(VariantsConfig::class),
            $app->make(DatabaseManager::class)->connection(),
        ));
        $this->app->scoped(DimensionIds::class, static fn (Application $app): DimensionIds => new DimensionIds(
            $app->make(VariantsConfig::class),
            $app->make(DatabaseManager::class)->connection(),
        ));

        $this->registerSchemas();
    }

    /**
     * Laravel merges the package configuration one level deep, so an
     * application that overrides a single option of a group would lose the
     * group's other options. The groups are merged key by key; a group that
     * is not an array is left as configured, for ContentDimensionsConfig to
     * report. A cached configuration was merged before it was cached.
     */
    private function mergeNestedConfigGroups(): void
    {
        if ($this->app instanceof CachesConfiguration && $this->app->configurationIsCached()) {
            return;
        }

        $config = $this->app->make(Repository::class);
        $defaults = require $this->package->basePath('/../config/tipi/content-dimensions.php');

        foreach (self::NESTED_GROUPS as $group) {
            $key = self::CONFIG.'.'.$group;
            $configured = $config->get($key);

            if (is_array($configured)) {
                $config->set($key, array_replace($defaults[$group], $configured));
            }
        }
    }

    /**
     * The configuration objects, validated when first resolved. The groups
     * are the root object's own instances.
     */
    private function registerConfiguration(): void
    {
        $this->app->singleton(ContentDimensionsConfig::class, static function (Application $app): ContentDimensionsConfig {
            $config = $app->make(Repository::class)->get(self::CONFIG);

            if (! is_array($config)) {
                throw InvalidContentDimensionsConfigurationException::invalid('', 'an array', $config);
            }

            return ContentDimensionsConfig::fromArray($config);
        });

        $this->app->singleton(SharedTableConfig::class, static fn (Application $app): SharedTableConfig => $app->make(ContentDimensionsConfig::class)->shared);
        $this->app->singleton(PolymorphicConfig::class, static fn (Application $app): PolymorphicConfig => $app->make(ContentDimensionsConfig::class)->polymorphic);
        $this->app->singleton(VariantsConfig::class, static fn (Application $app): VariantsConfig => $app->make(ContentDimensionsConfig::class)->variants);
    }

    /**
     * The shared table, registered with DB Schema when one of its commands
     * resolves the registry; ordinary requests never run this. The key type
     * picks the schema variant.
     */
    private function registerSchemas(): void
    {
        $this->callAfterResolving(SchemaRegistry::class, static function (SchemaRegistry $registry, Application $app): void {
            $config = $app->make(ContentDimensionsConfig::class);

            if ($config->shared->registerSchema) {
                $registry->register($config->polymorphic->resolvedKeyType()->schema());
            }

            // Variants tables: generated from each model's declarations.
            if ($config->variants->models !== []) {
                $generator = new SchemaGenerator($config->variants->schemaPath ?? $app->storagePath('framework/tipi-schemas'));
                $variants = $app->make(VariantRegistry::class);

                $registry->register([DimensionValueSchema::class, VariantStateSchema::class]);

                foreach ($config->variants->models as $model) {
                    $registry->register($generator->classes($variants->layout($model)));
                }
            }
        });
    }
}
