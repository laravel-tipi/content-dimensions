<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions;

use Closure;
use Illuminate\Contracts\Container\Container;
use Tipi\ContentDimensions\Config\ContentDimensionsConfig;
use Tipi\ContentDimensions\Contracts\CandidateResolver;
use Tipi\ContentDimensions\Contracts\Dimension;
use Tipi\ContentDimensions\Contracts\ListsValues;
use Tipi\ContentDimensions\Contracts\ValidatesValues;
use Tipi\ContentDimensions\Exceptions\DimensionNotFoundException;
use Tipi\ContentDimensions\Exceptions\InvalidContentDimensionsConfigurationException;
use Tipi\ContentDimensions\Exceptions\InvalidCoordinateException;
use Tipi\ContentDimensions\Exceptions\InvalidDimensionalModelException;
use Tipi\ContentDimensions\Exceptions\InvalidDimensionException;

/**
 * The registered dimensions, in registration order: the configured
 * classes first, then those registered by other packages, typically from
 * a callAfterResolving(DimensionRegistry::class, ...) callback.
 *
 * Holds no context state: current values come from the dimensions
 * themselves, and within() delegates to them.
 */
final class DimensionRegistry
{
    /**
     * @var array<string, Dimension>
     */
    private array $dimensions = [];

    /**
     * @var array<class-string, ModelDimensions>
     */
    private array $models = [];

    /**
     * @var array<class-string<CandidateResolver>, CandidateResolver>
     */
    private array $resolvers = [];

    public function __construct(
        private readonly ContentDimensionsConfig $config,
        private readonly Container $container,
    ) {
        foreach ($config->dimensions as $class) {
            $this->register($container->make($class));
        }
    }

    /**
     * @throws InvalidDimensionException
     */
    public function register(Dimension $dimension): void
    {
        $key = $dimension->key();

        if (! Coordinate::isValidKey($key)) {
            throw InvalidDimensionException::invalidKey($dimension::class, $key);
        }

        if (isset($this->dimensions[$key])) {
            throw InvalidDimensionException::duplicateKey($key);
        }

        $this->dimensions[$key] = $dimension;
        $this->models = [];
    }

    public function has(string $key): bool
    {
        return isset($this->dimensions[$key]);
    }

    /**
     * @throws DimensionNotFoundException
     */
    public function get(string $key): Dimension
    {
        return $this->dimensions[$key] ?? throw new DimensionNotFoundException($key);
    }

    /**
     * @return array<string, Dimension> In registration order.
     */
    public function all(): array
    {
        return $this->dimensions;
    }

    /**
     * @return list<string> In registration order.
     */
    public function keys(): array
    {
        return array_keys($this->dimensions);
    }

    /**
     * The dimension's values with their labels, in display order, or null
     * when it can't list them (it doesn't implement ListsValues).
     *
     * @return array<string, string>|null
     *
     * @throws DimensionNotFoundException
     */
    public function values(string $key): ?array
    {
        $dimension = $this->get($key);

        return $dimension instanceof ListsValues ? $dimension->values() : null;
    }

    /**
     * The package-wide fallback order: first gives way first.
     *
     * @return list<string>
     *
     * @throws InvalidContentDimensionsConfigurationException
     */
    public function fallbackOrder(): array
    {
        $registered = $this->keys();
        $order = $this->config->fallbackOrder;

        if ($order === null) {
            return $registered;
        }

        if (count($order) !== count($registered) || array_diff($order, $registered) !== []) {
            throw InvalidContentDimensionsConfigurationException::fallbackOrderMismatch($order, $registered);
        }

        return $order;
    }

    /**
     * @return class-string<CandidateResolver>
     */
    public function defaultResolver(): string
    {
        return $this->config->resolver;
    }

    /**
     * @param  class-string<CandidateResolver>  $class
     */
    public function resolver(string $class): CandidateResolver
    {
        return $this->resolvers[$class] ??= $this->container->make($class);
    }

    /**
     * The current value of one dimension.
     *
     * @throws DimensionNotFoundException
     * @throws InvalidDimensionException
     */
    public function currentValue(string $key): string
    {
        $value = $this->get($key)->current();

        if (! Coordinate::isValidValue($value)) {
            throw InvalidDimensionException::invalidCurrent($key, $value);
        }

        return $value;
    }

    /**
     * The current coordinate of the given dimensions, or of all of them.
     *
     * @param  list<string>|null  $keys
     *
     * @throws DimensionNotFoundException
     * @throws InvalidDimensionException
     */
    public function current(?array $keys = null): Coordinate
    {
        $values = [];

        foreach ($keys ?? $this->keys() as $key) {
            $values[$key] = $this->currentValue($key);
        }

        return Coordinate::of($values);
    }

    /**
     * A coordinate of registered dimensions, its values checked by
     * dimensions that implement ValidatesValues.
     *
     * @param  array<array-key, mixed>|Coordinate  $values
     *
     * @throws InvalidCoordinateException
     * @throws DimensionNotFoundException
     */
    public function coordinate(array|Coordinate $values): Coordinate
    {
        $coordinate = $values instanceof Coordinate ? $values : Coordinate::of($values);

        foreach ($coordinate->values() as $key => $value) {
            $dimension = $this->get($key);

            if ($dimension instanceof ValidatesValues && ! $dimension->has($value)) {
                throw InvalidCoordinateException::unknownValue($key, $value);
            }
        }

        return $coordinate;
    }

    /**
     * The value followed by its fallbacks, as the dimension returns them.
     *
     * @return non-empty-list<string>
     *
     * @throws DimensionNotFoundException
     * @throws InvalidDimensionException
     */
    public function chain(string $key, string $value): array
    {
        $fallbacks = $this->get($key)->fallbacks($value);

        if (! array_is_list($fallbacks)) {
            throw InvalidDimensionException::invalidFallbacks($key, $value, 'expected a list');
        }

        foreach ($fallbacks as $fallback) {
            if (! is_string($fallback) || ! Coordinate::isValidValue($fallback)) {
                throw InvalidDimensionException::invalidFallbacks($key, $value, 'every value must be a string matching '.Coordinate::VALUE_PATTERN);
            }

            if ($fallback === $value) {
                throw InvalidDimensionException::invalidFallbacks($key, $value, 'the chain contains the value itself');
            }
        }

        if (count(array_unique($fallbacks)) !== count($fallbacks)) {
            throw InvalidDimensionException::invalidFallbacks($key, $value, 'the chain contains a value twice');
        }

        return [$value, ...$fallbacks];
    }

    /**
     * Run the callback with the given values current, each scoped by its
     * own dimension (outermost first, in registration order).
     *
     * @template TReturn
     *
     * @param  array<string, string>|Coordinate  $values
     * @param  Closure(): TReturn  $callback
     * @return TReturn
     *
     * @throws InvalidCoordinateException
     * @throws DimensionNotFoundException
     */
    public function within(array|Coordinate $values, Closure $callback): mixed
    {
        $coordinate = $this->coordinate($values);
        $run = $callback;

        foreach (array_reverse($this->keys()) as $key) {
            if (! $coordinate->has($key)) {
                continue;
            }

            $dimension = $this->dimensions[$key];
            $value = $coordinate->get($key);
            $inner = $run;
            $run = static fn (): mixed => $dimension->within($value, $inner);
        }

        return $run();
    }

    /**
     * The validated dimensional view of a class.
     *
     * @param  class-string  $class
     *
     * @throws InvalidDimensionalModelException
     */
    public function model(string $class): ModelDimensions
    {
        return $this->models[$class] ??= ModelDimensions::resolve($class, $this);
    }
}
