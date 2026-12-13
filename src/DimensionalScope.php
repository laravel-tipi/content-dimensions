<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions;

use Illuminate\Database\Eloquent\Model;
use Tipi\ContentDimensions\Contracts\DimensionalModel;

/**
 * A model seen at given dimension values: $wine->at(market: 'germany').
 *
 * Dimensional attributes read like the model reads them within() those
 * values (with fallback) and write at those values, the context filling
 * dimensions that allow implicit writes. Other attributes pass through
 * to the model.
 *
 * @template TModel of Model&DimensionalModel
 */
final readonly class DimensionalScope
{
    /**
     * @param  TModel  $model
     */
    public function __construct(
        private Model&DimensionalModel $model,
        private Coordinate $at,
    ) {}

    /**
     * @return TModel
     */
    public function model(): Model&DimensionalModel
    {
        return $this->model;
    }

    /**
     * The given values; dimensions left out follow the context.
     */
    public function coordinate(): Coordinate
    {
        return $this->at;
    }

    /**
     * @param  bool|list<string>  $fallback
     */
    public function get(string $attribute, bool|array $fallback = true): mixed
    {
        return $this->model->getDimensionalValue($attribute, $this->at, $fallback);
    }

    /**
     * @param  bool|list<string>  $fallback
     */
    public function resolve(string $attribute, bool|array $fallback = true): ResolvedValue
    {
        return $this->model->resolveDimensionalValue($attribute, $this->at, $fallback);
    }

    /**
     * Whether a value is stored exactly at the coordinate.
     */
    public function has(string $attribute): bool
    {
        return $this->model->hasDimensionalValue($attribute, $this->at);
    }

    /**
     * @return TModel
     */
    public function set(string $attribute, mixed $value): Model&DimensionalModel
    {
        return $this->model->setDimensionalValue($attribute, $this->at, $value);
    }

    /**
     * @param  array<string, mixed>  $values  Attribute => value.
     * @return TModel
     */
    public function fill(array $values): Model&DimensionalModel
    {
        foreach (array_keys($values) as $attribute) {
            $this->model->getModelDimensions()->writeCoordinate((string) $attribute, $this->at);
        }

        foreach ($values as $attribute => $value) {
            $this->model->setDimensionalValue((string) $attribute, $this->at, $value);
        }

        return $this->model;
    }

    /**
     * @return TModel
     */
    public function forget(string $attribute): Model&DimensionalModel
    {
        return $this->model->forgetDimensionalValue($attribute, $this->at);
    }

    /**
     * Forget everything stored exactly at these values (values, and the
     * dimensional pivot relations when the model is saved), so reads fall
     * back again.
     *
     * @return TModel
     */
    public function inheritAll(): Model&DimensionalModel
    {
        return $this->model->inheritDimensionalValues($this->at);
    }

    public function __get(string $attribute): mixed
    {
        return $this->model->isDimensionalAttribute($attribute)
            ? $this->get($attribute)
            : $this->model->getAttribute($attribute);
    }

    public function __set(string $attribute, mixed $value): void
    {
        if ($this->model->isDimensionalAttribute($attribute)) {
            $this->set($attribute, $value);
        } else {
            $this->model->setAttribute($attribute, $value);
        }
    }

    public function __isset(string $attribute): bool
    {
        return $this->__get($attribute) !== null;
    }
}
