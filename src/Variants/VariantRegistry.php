<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Variants;

use Illuminate\Database\Eloquent\Model;
use Tipi\ContentDimensions\Config\VariantsConfig;
use Tipi\ContentDimensions\DimensionRegistry;
use Tipi\ContentDimensions\Exceptions\InvalidDimensionalModelException;

/**
 * The variants layouts of HasVariants models, and the ids of dimension
 * values. Scoped like the dimension registry: rebuilt for every request
 * and job.
 *
 * @internal
 */
final class VariantRegistry
{
    /**
     * @var array<class-string, VariantLayout>
     */
    private array $layouts = [];

    public function __construct(
        public readonly VariantsConfig $config,
        public readonly DimensionIds $ids,
        private readonly DimensionRegistry $dimensions,
    ) {}

    /**
     * @param  class-string<Model>  $class
     *
     * @throws InvalidDimensionalModelException
     */
    public function layout(string $class): VariantLayout
    {
        return $this->layouts[$class] ??= VariantLayout::resolve($class, $this->dimensions->model($class), $this->config);
    }
}
