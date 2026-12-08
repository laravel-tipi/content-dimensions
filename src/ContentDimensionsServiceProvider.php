<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Foundation\Application;
use Spatie\LaravelPackageTools\Package;
use Spatie\LaravelPackageTools\PackageServiceProvider;
use Tipi\ContentDimensions\Config\ContentDimensionsConfig;
use Tipi\ContentDimensions\Exceptions\InvalidContentDimensionsConfigurationException;

/**
 * Registers the package lazily: the configuration is validated, and the
 * dimensions are resolved, when the registry is first needed.
 */
final class ContentDimensionsServiceProvider extends PackageServiceProvider
{
    public const string CONFIG = 'tipi.content-dimensions';

    public function configurePackage(Package $package): void
    {
        $package
            ->name('content-dimensions')
            ->hasConfigFile('tipi/content-dimensions');
    }

    public function packageRegistered(): void
    {
        $this->app->singleton(ContentDimensionsConfig::class, static function (Application $app): ContentDimensionsConfig {
            $config = $app->make(Repository::class)->get(self::CONFIG);

            if (! is_array($config)) {
                throw InvalidContentDimensionsConfigurationException::invalid('', 'an array', $config);
            }

            return ContentDimensionsConfig::fromArray($config);
        });

        // Scoped: dimensions often read request-scoped services (the
        // current locale context, the current market), so the registry and
        // its dimension instances are rebuilt for every request and job.
        $this->app->scoped(DimensionRegistry::class);
    }
}
