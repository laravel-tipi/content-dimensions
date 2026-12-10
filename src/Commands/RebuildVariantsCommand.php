<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Commands;

use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Tipi\ContentDimensions\Concerns\LoadsDimensionalRows;
use Tipi\ContentDimensions\Config\VariantsConfig;
use Tipi\ContentDimensions\Contracts\DimensionalModel;
use Tipi\ContentDimensions\Variants\Materializer;
use Tipi\ContentDimensions\Variants\VariantScope;
use Tipi\ContentDimensions\Variants\VariantStates;

/**
 * Recompute the variants of every model (or of the given models): after
 * changing the served values, a fallback chain or a model's declarations,
 * or after writing values without Eloquent (raw queries, imports).
 *
 * It records the structure the variants were built for, which
 * content-dimensions:status compares with the current one. Each chunk of
 * models is replaced in one transaction, so a model's
 * variants are always complete; while the command runs, models not
 * rebuilt yet keep their previous variants.
 */
final class RebuildVariantsCommand extends Command
{
    protected $signature = 'content-dimensions:rebuild
        {models?* : Model classes (default: every model in tipi.content-dimensions.variants.models)}
        {--chunk=500 : Models per transaction}';

    protected $description = 'Recompute the resolved variants of HasVariants models';

    public function handle(VariantsConfig $config, Materializer $materializer, VariantStates $states): int
    {
        $given = $this->argument('models');
        $models = is_array($given) && $given !== [] ? $given : $config->models;
        $chunk = max(1, (int) $this->option('chunk'));

        foreach ($models as $class) {
            if (! in_array($class, $config->models, true)) {
                $this->components->error("[{$class}] is not listed in tipi.content-dimensions.variants.models.");

                return self::FAILURE;
            }

            /** @var Model $model */
            $model = new $class;
            $pruned = $materializer->pruneUnserved($class);
            $count = 0;

            /** @var Builder<Model> $query */
            $query = $class::query()->withoutGlobalScopes([VariantScope::class, SoftDeletingScope::class]);

            if (isset(class_uses_recursive($class)[LoadsDimensionalRows::class])) {
                $query->with('dimensionalValues');
            }

            $query->chunkById($chunk, function ($models) use ($materializer, &$count): void {
                $materializer->rebuild(array_values(array_filter($models->all(), static fn (Model $model): bool => $model instanceof DimensionalModel)));
                $count += $models->count();
            }, $model->getKeyName());

            $states->record($class);

            $this->components->info("{$class}: rebuilt {$count} models".($pruned > 0 ? ", pruned {$pruned} variants of unserved contexts" : '').'.');
        }

        return self::SUCCESS;
    }
}
