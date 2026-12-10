<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Benchmarks\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Catalog models relate to the models of their own case: Table\Wine to
 * Table\Brand.
 */
trait RelatesWithinCase
{
    /**
     * @return class-string<Model>
     */
    protected static function caseModel(string $name): string
    {
        return substr(static::class, 0, (int) strrpos(static::class, '\\')).'\\'.$name;
    }
}
