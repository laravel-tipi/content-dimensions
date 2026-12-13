<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Facades;

use Closure;
use Illuminate\Support\Facades\Facade;
use Tipi\ContentDimensions\Contracts\CandidateResolver;
use Tipi\ContentDimensions\Contracts\Dimension;
use Tipi\ContentDimensions\Coordinate;
use Tipi\ContentDimensions\DimensionRegistry;
use Tipi\ContentDimensions\ModelDimensions;

/**
 * @method static void register(Dimension $dimension)
 * @method static bool has(string $key)
 * @method static Dimension get(string $key)
 * @method static array<string, Dimension> all()
 * @method static list<string> keys()
 * @method static array<string, string>|null values(string $key)
 * @method static list<string> fallbackOrder()
 * @method static class-string<CandidateResolver> defaultResolver()
 * @method static string currentValue(string $key)
 * @method static Coordinate current(?list<string> $keys = null)
 * @method static Coordinate coordinate(array<string, string>|Coordinate $values)
 * @method static list<string> chain(string $key, string $value)
 * @method static mixed within(array<string, string>|Coordinate $values, Closure $callback)
 * @method static ModelDimensions model(string $class)
 *
 * @see DimensionRegistry
 */
final class Dimensions extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return DimensionRegistry::class;
    }
}
