<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Commands;

use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Query\Builder;
use Tipi\ContentDimensions\Config\ContentDimensionsConfig;
use Tipi\ContentDimensions\Support\MorphKeyType;

/**
 * Deletes shared storage values whose model no longer exists. Models
 * delete their values themselves; values are left behind only when models
 * are deleted without Eloquent (query builder deletes, raw SQL, cascades
 * from other tables). Run it after such deletes, or on a schedule.
 */
final class PruneOrphanedValuesCommand extends Command
{
    protected $signature = 'content-dimensions:prune-orphans
        {--pretend : Count the orphaned values without deleting them}';

    protected $description = 'Delete shared dimensional values whose model no longer exists';

    public function handle(ContentDimensionsConfig $config): int
    {
        /** @var Model $rows */
        $rows = new ($config->shared->model);

        if (! $rows->getConnection()->getSchemaBuilder()->hasTable($rows->getTable())) {
            $this->components->info("[{$rows->getTable()}] does not exist: nothing to prune.");

            return self::SUCCESS;
        }

        $keyType = $config->polymorphic->resolvedKeyType();

        foreach ($rows->newQuery()->toBase()->distinct()->orderBy('owner_type')->pluck('owner_type') as $type) {
            $this->prune($rows, (string) $type, $keyType);
        }

        return self::SUCCESS;
    }

    private function prune(Model $rows, string $type, MorphKeyType $keyType): void
    {
        $owner = Relation::getMorphedModel($type) ?? $type;
        $table = $rows->getTable();

        if (! class_exists($owner) || ! is_a($owner, Model::class, true)) {
            $this->components->warn("[{$table}] Skipped [{$type}]: no model class. Delete its values yourself if the model was removed.");

            return;
        }

        /** @var Model $model */
        $model = new $owner;

        if ($model->getConnection()->getName() !== $rows->getConnection()->getName()) {
            $this->components->warn("[{$table}] Skipped [{$type}]: the model is on another connection.");

            return;
        }

        $connection = $rows->getConnection();
        $grammar = $connection->getQueryGrammar();
        $ownerKey = $keyType->ownerKeySql($connection, $grammar->wrap($model->getQualifiedKeyName()));

        $orphans = $rows->newQuery()->toBase()
            ->where('owner_type', $type)
            ->whereNotExists(static fn (Builder $query): Builder => $query
                ->selectRaw('1')
                ->from($model->getTable())
                ->whereRaw($grammar->wrap($rows->qualifyColumn('owner_id'))." = {$ownerKey}"));

        $count = $this->option('pretend') ? $orphans->count() : $orphans->delete();

        $this->components->info(sprintf('[%s] %s %d orphaned values of [%s].', $table, $this->option('pretend') ? 'Found' : 'Deleted', $count, $type));
    }
}
