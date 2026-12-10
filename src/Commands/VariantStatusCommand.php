<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Commands;

use Illuminate\Console\Command;
use Tipi\ContentDimensions\Config\VariantsConfig;
use Tipi\ContentDimensions\Variants\VariantStates;

/**
 * Whether each HasVariants model's variants match its current structure
 * (served values, fallback chains and orders, resolvers, declarations).
 * Fails when any is stale or was never rebuilt, so deployments can run it
 * and rebuild when needed.
 */
final class VariantStatusCommand extends Command
{
    protected $signature = 'content-dimensions:status';

    protected $description = 'Show whether the resolved variants match the current structure';

    public function handle(VariantsConfig $config, VariantStates $states): int
    {
        if ($config->models === []) {
            $this->components->info('No models use variants (tipi.content-dimensions.variants.models).');

            return self::SUCCESS;
        }

        $ok = true;

        foreach ($config->models as $class) {
            $state = $states->state($class);
            $ok = $ok && $state === VariantStates::CURRENT;

            $this->components->twoColumnDetail($class, match ($state) {
                VariantStates::CURRENT => '<fg=green>current</>',
                VariantStates::STALE => '<fg=red>stale: run php artisan content-dimensions:rebuild</>',
                default => '<fg=yellow>never rebuilt: run php artisan content-dimensions:rebuild</>',
            });
        }

        return $ok ? self::SUCCESS : self::FAILURE;
    }
}
