<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Commands;

use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Model;
use Tipi\ContentDimensions\Config\VariantsConfig;
use Tipi\ContentDimensions\Contracts\DimensionalModel;
use Tipi\ContentDimensions\Coordinate;
use Tipi\ContentDimensions\Relations\DimensionalBelongsToMany;
use Tipi\ContentDimensions\Relations\DimensionalMorphToMany;

/**
 * Move every value (and dimensional pivot relation rows) stored at one
 * value of a dimension to another: a market or locale renamed or merged.
 * Each model is moved in one save, so its variants follow.
 *
 * Every model is checked before anything changes: a model that has values
 * at both values stops the command, unless --merge keeps those already at
 * the new value. Run it while both values are valid for the dimension.
 */
final class RenameDimensionValueCommand extends Command
{
    protected $signature = 'content-dimensions:rename-value
        {dimension : The dimension key, such as market}
        {from : The value to move from}
        {to : The value to move to}
        {--model=* : Model classes (default: tipi.content-dimensions.variants.models)}
        {--merge : Keep values already stored at the new value instead of stopping}
        {--dry-run : Report what would change without changing anything}
        {--chunk=200 : Models per query}';

    protected $description = 'Move the values stored at one value of a dimension to another';

    public function handle(VariantsConfig $config): int
    {
        [$dimension, $old, $new] = [$this->argument('dimension'), $this->argument('from'), $this->argument('to')];

        if (! is_string($dimension) || ! is_string($old) || ! is_string($new) || $old === $new) {
            $this->components->error('Give a dimension and two different values.');

            return self::FAILURE;
        }

        $from = [$dimension => $old];
        $to = [$dimension => $new];
        $merge = (bool) $this->option('merge');
        $given = $this->option('model');
        $classes = is_array($given) && $given !== [] ? $given : $config->models;
        $chunk = max(1, (int) $this->option('chunk'));

        if ($classes === []) {
            $this->components->error('Name the models with --model.');

            return self::FAILURE;
        }

        foreach ($classes as $class) {
            if (! is_string($class) || ! is_subclass_of($class, Model::class) || ! is_subclass_of($class, DimensionalModel::class)) {
                $this->components->error('['.(is_string($class) ? $class : get_debug_type($class)).'] is not a dimensional model.');

                return self::FAILURE;
            }
        }

        // Check every model before changing any.
        $moving = [];
        $conflicts = [];

        foreach ($classes as $class) {
            $moving[$class] = 0;

            $this->each($class, $chunk, function (Model&DimensionalModel $model) use ($from, $to, &$moving, &$conflicts, $class): void {
                [$moves, $clashes] = $this->inspect($model, $from, $to);
                $moving[$class] += $moves > 0 ? 1 : 0;

                if ($clashes !== []) {
                    $conflicts[] = "{$class} [{$model->getKey()}]: ".implode(', ', $clashes);
                }
            });
        }

        if ($conflicts !== [] && ! $merge) {
            $this->components->error('Values are stored at both values; nothing was changed. Run again with --merge to keep those at the new value:');

            foreach (array_slice($conflicts, 0, 20) as $conflict) {
                $this->line("  {$conflict}");
            }

            return self::FAILURE;
        }

        foreach ($classes as $class) {
            $skipped = $this->unsupportedRelations($class);

            if ($skipped !== []) {
                $this->components->warn("{$class}: relations [".implode(', ', $skipped).'] are not pivot relations and are not renamed: update their coordinate columns yourself.');
            }

            if ($this->option('dry-run')) {
                $this->components->info("{$class}: {$moving[$class]} models would change.");

                continue;
            }

            $this->each($class, $chunk, static function (Model&DimensionalModel $model) use ($from, $to): void {
                $model->copyDimensionalValues($from, $to, relations: true)->inheritDimensionalValues($from)->save();
            });

            $this->components->info("{$class}: {$moving[$class]} models moved from [{$old}] to [{$new}].");
        }

        return self::SUCCESS;
    }

    /**
     * @param  class-string  $class
     * @param  callable(Model&DimensionalModel): void  $callback
     */
    private function each(string $class, int $chunk, callable $callback): void
    {
        /** @var class-string<Model> $class */
        $model = new $class;

        // Without global scopes: soft-deleted models, and models missing at
        // the current context (variants), move too.
        $class::query()->withoutGlobalScopes()->chunkById($chunk, static function ($models) use ($callback): void {
            foreach ($models as $model) {
                if ($model instanceof DimensionalModel) {
                    $callback($model);
                }
            }
        }, $model->getKeyName());
    }

    /**
     * How many values and relation coordinates the model has at the old
     * value, and which of them also exist at the new value.
     *
     * @param  array<string, string>  $from
     * @param  array<string, string>  $to
     * @return array{0: int, 1: list<string>}
     */
    private function inspect(Model&DimensionalModel $model, array $from, array $to): array
    {
        $dimension = (string) array_key_first($from);
        $moves = 0;
        $clashes = [];
        $values = $model->getDimensionalValues();

        foreach ($values as $key => $attributes) {
            $coordinate = Coordinate::fromKey($key);

            if ($coordinate->has($dimension) && $coordinate->get($dimension) === $from[$dimension]) {
                $target = $coordinate->with($dimension, $to[$dimension])->key();

                foreach (array_keys($attributes) as $attribute) {
                    $moves++;

                    if (($values[$target][$attribute] ?? null) !== null) {
                        $clashes[] = "{$attribute} at {$target}";
                    }
                }
            }
        }

        foreach ($model->getModelDimensions()->relations() as $relation) {
            $built = method_exists($model, $relation) ? $model->{$relation}() : null;

            if (! $built instanceof DimensionalBelongsToMany && ! $built instanceof DimensionalMorphToMany) {
                continue;
            }

            $stored = $built->storedCoordinateKeys();

            foreach ($stored as $key) {
                $coordinate = Coordinate::fromKey($key);

                if ($coordinate->has($dimension) && $coordinate->get($dimension) === $from[$dimension]) {
                    $moves++;

                    if (in_array($coordinate->with($dimension, $to[$dimension])->key(), $stored, true)) {
                        $clashes[] = "{$relation} at ".$coordinate->with($dimension, $to[$dimension])->key();
                    }
                }
            }
        }

        return [$moves, $clashes];
    }

    /**
     * The model's dimensional relations the command can't rename.
     *
     * @param  class-string  $class
     * @return list<string>
     */
    private function unsupportedRelations(string $class): array
    {
        /** @var Model&DimensionalModel $model */
        $model = new $class;
        $skipped = [];

        foreach ($model->getModelDimensions()->relations() as $relation) {
            $built = $model->{$relation}();

            if (! $built instanceof DimensionalBelongsToMany && ! $built instanceof DimensionalMorphToMany) {
                $skipped[] = $relation;
            }
        }

        return $skipped;
    }
}
