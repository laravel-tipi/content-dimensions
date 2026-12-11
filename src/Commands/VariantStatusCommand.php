<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Commands;

use Illuminate\Console\Command;
use Tipi\ContentDimensions\Config\VariantsConfig;
use Tipi\ContentDimensions\Contracts\ContextualFallbacks;
use Tipi\ContentDimensions\DimensionRegistry;
use Tipi\ContentDimensions\Variants\VariantStates;

/**
 * Whether each HasVariants model's variants match its current structure
 * (served values, fallback chains and orders, resolvers, declarations).
 * Fails when any is stale or was never rebuilt, so deployments can run it
 * and rebuild when needed.
 *
 * Also warns about models whose dimensions have fallbacks that depend on
 * the context (Contracts\ContextualFallbacks): their variants hold the
 * fallback of whichever context wrote them.
 */
final class VariantStatusCommand extends Command
{
    protected $signature = 'content-dimensions:status';

    protected $description = 'Show whether the resolved variants match the current structure';

    public function handle(VariantsConfig $config, VariantStates $states, DimensionRegistry $registry): int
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

            foreach ($this->contextualDimensions($registry, $class) as $dimension) {
                $this->components->warn("{$class}: the fallbacks of [{$dimension}] depend on the context, but variants store the fallback of the context that wrote them. Use fallbacks that are the same in every context.");
            }
        }

        return $ok ? self::SUCCESS : self::FAILURE;
    }

    /**
     * @param  class-string  $class
     * @return list<string>
     */
    private function contextualDimensions(DimensionRegistry $registry, string $class): array
    {
        $model = $registry->model($class);
        $keys = [];

        foreach ($model->attributes() as $attribute) {
            foreach ($model->dimensionsOf($attribute) as $key) {
                $keys[$key] = true;
            }
        }

        return array_values(array_filter(array_keys($keys), static function (string $key) use ($registry): bool {
            $dimension = $registry->get($key);

            return $dimension instanceof ContextualFallbacks && $dimension->fallbacksDependOnContext();
        }));
    }
}
