<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Variants;

use Illuminate\Database\Eloquent\Model;
use WeakMap;

/**
 * The models one query fetched: the first read of a dimensional attribute
 * of any of them loads the variants of all of them at that context, so a
 * page of models costs one query per variants table, and models whose
 * dimensional attributes are never read cost nothing.
 *
 * @internal
 */
final class VariantBatch
{
    /**
     * Each model's batch. Kept outside the models, so serializing one model
     * never serializes the others, and freed with them.
     *
     * @var WeakMap<Model, self>|null
     */
    private static ?WeakMap $batches = null;

    /**
     * @var array<string, true> Context keys already loaded.
     */
    private array $loaded = [];

    /**
     * @param  list<Model>  $models
     */
    public function __construct(public readonly array $models) {}

    /**
     * Group the models: each one's batch is this one.
     *
     * @param  list<Model>  $models
     */
    public static function of(array $models): void
    {
        $batch = new self($models);
        self::$batches ??= new WeakMap;

        foreach ($models as $model) {
            self::$batches[$model] = $batch;
        }
    }

    /**
     * The batch the model was fetched in, if any.
     */
    public static function for(Model $model): ?self
    {
        return self::$batches[$model] ?? null;
    }

    /**
     * Forget the model's batch: it reads on its own from now on.
     */
    public static function forget(Model $model): void
    {
        if (self::$batches !== null) {
            unset(self::$batches[$model]);
        }
    }

    /**
     * Load the batch at the context once.
     *
     * @param  array<string, string>  $at  The context's values.
     */
    public function load(string $context, array $at): void
    {
        if (isset($this->loaded[$context])) {
            return;
        }

        $this->loaded[$context] = true;
        app(VariantLoader::class)->load($this->models, $at);
    }
}
