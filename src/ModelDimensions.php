<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions;

use Tipi\ContentDimensions\Contracts\CandidateResolver;
use Tipi\ContentDimensions\Exceptions\AttributeNotDimensionalException;
use Tipi\ContentDimensions\Exceptions\DimensionNotFoundException;
use Tipi\ContentDimensions\Exceptions\ImplicitWriteNotAllowedException;
use Tipi\ContentDimensions\Exceptions\InvalidCoordinateException;
use Tipi\ContentDimensions\Exceptions\InvalidDimensionalModelException;
use Tipi\ContentDimensions\Exceptions\InvalidDimensionException;
use Tipi\ContentDimensions\Support\DeclarationReader;

/**
 * The dimensional attributes of a class, validated against the registered
 * dimensions, with each attribute's dimensions in its effective fallback
 * order (attribute override, then class override, then configuration) and
 * its candidate resolver.
 *
 * Obtained from DimensionRegistry::model().
 */
final readonly class ModelDimensions
{
    /**
     * @param  class-string  $class
     * @param  array<string, non-empty-list<string>>  $dimensions  Attribute => dimension keys in fallback order.
     * @param  array<string, class-string<CandidateResolver>>  $resolvers  Attribute => resolver.
     */
    private function __construct(
        public string $class,
        private array $dimensions,
        private array $resolvers,
        private DimensionRegistry $registry,
    ) {}

    /**
     * @param  class-string  $class
     *
     * @throws InvalidDimensionalModelException
     */
    public static function resolve(string $class, DimensionRegistry $registry): self
    {
        $declaration = DeclarationReader::of($class);
        $orders = array_filter([$declaration->order, ...array_values($declaration->attributeOrders)]);

        foreach ([...array_values($declaration->attributes), ...$orders] as $keys) {
            foreach ($keys as $key) {
                if (! $registry->has($key)) {
                    throw InvalidDimensionalModelException::unknownDimension($class, $key, $registry->keys());
                }
            }
        }

        $dimensions = [];
        $resolvers = [];

        foreach ($declaration->attributes as $attribute => $keys) {
            $order = $declaration->attributeOrders[$attribute] ?? $declaration->order ?? $registry->fallbackOrder();
            $missing = array_diff($keys, $order);

            if ($missing !== []) {
                throw InvalidDimensionalModelException::invalidDeclaration($class, sprintf(
                    'the fallback order [%s] of [%s] does not list [%s]',
                    implode(', ', $order),
                    $attribute,
                    implode(', ', $missing),
                ));
            }

            $dimensions[$attribute] = array_values(array_intersect($order, $keys));
            $resolvers[$attribute] = $declaration->attributeResolvers[$attribute]
                ?? $declaration->resolver
                ?? $registry->defaultResolver();
        }

        return new self($class, $dimensions, $resolvers, $registry);
    }

    /**
     * @return list<string>
     */
    public function attributes(): array
    {
        return array_keys($this->dimensions);
    }

    public function isDimensional(string $attribute): bool
    {
        return isset($this->dimensions[$attribute]);
    }

    /**
     * The attribute's dimensions in its fallback order: first gives way first.
     *
     * @return non-empty-list<string>
     *
     * @throws AttributeNotDimensionalException
     */
    public function dimensionsOf(string $attribute): array
    {
        return $this->dimensions[$attribute] ?? throw new AttributeNotDimensionalException($this->class, $attribute);
    }

    /**
     * @return class-string<CandidateResolver>
     *
     * @throws AttributeNotDimensionalException
     */
    public function resolverOf(string $attribute): string
    {
        $this->dimensionsOf($attribute);

        return $this->resolvers[$attribute];
    }

    /**
     * The coordinate the attribute is read or written at: the given values
     * for its dimensions, the current values for the rest. Values of
     * dimensions the attribute does not vary by are ignored, but must
     * still be valid.
     *
     * @param  array<string, string>|Coordinate  $at
     *
     * @throws AttributeNotDimensionalException
     * @throws InvalidCoordinateException
     * @throws DimensionNotFoundException
     * @throws InvalidDimensionException
     */
    public function coordinate(string $attribute, array|Coordinate $at = []): Coordinate
    {
        $at = $this->registry->coordinate($at);
        $values = [];

        foreach ($this->dimensionsOf($attribute) as $key) {
            $values[$key] = $at->has($key) ? $at->get($key) : $this->registry->currentValue($key);
        }

        return Coordinate::of($values);
    }

    /**
     * The coordinate a write stores the attribute at. A write must name
     * every dimension of the attribute that does not allow implicit
     * writes; the others may come from the context.
     *
     * @param  array<string, string>|Coordinate  $at
     *
     * @throws ImplicitWriteNotAllowedException
     * @throws AttributeNotDimensionalException
     * @throws InvalidCoordinateException
     * @throws DimensionNotFoundException
     * @throws InvalidDimensionException
     */
    public function writeCoordinate(string $attribute, array|Coordinate $at = []): Coordinate
    {
        $at = $this->registry->coordinate($at);

        foreach ($this->dimensionsOf($attribute) as $key) {
            if (! $at->has($key) && ! $this->registry->get($key)->allowsImplicitWrites()) {
                throw new ImplicitWriteNotAllowedException($this->class, $attribute, $key);
            }
        }

        return $this->coordinate($attribute, $at);
    }

    /**
     * Whether the coordinate has exactly the attribute's dimensions, so
     * the attribute can be stored at it.
     *
     * @throws AttributeNotDimensionalException
     */
    public function isCoordinateOf(string $attribute, Coordinate $coordinate): bool
    {
        $dimensions = $this->dimensionsOf($attribute);
        sort($dimensions);

        return $coordinate->dimensions() === $dimensions;
    }

    /**
     * Every coordinate key a read of any attribute may try at the given
     * values (the current values filling the rest): what eager loading
     * loads.
     *
     * @param  array<string, string>|Coordinate  $at
     * @return list<string>
     */
    public function candidateKeys(array|Coordinate $at = []): array
    {
        $keys = [];

        foreach ($this->attributes() as $attribute) {
            foreach ($this->candidates($attribute, $at) as $candidate) {
                $keys[$candidate->key()] = true;
            }
        }

        return array_keys($keys);
    }

    /**
     * Each dimension's chain at the attribute's coordinate, in fallback order.
     *
     * @param  array<string, string>|Coordinate  $at
     * @return array<string, non-empty-list<string>>
     *
     * @throws AttributeNotDimensionalException
     * @throws InvalidCoordinateException
     * @throws DimensionNotFoundException
     * @throws InvalidDimensionException
     */
    public function chains(string $attribute, array|Coordinate $at = []): array
    {
        $coordinate = $this->coordinate($attribute, $at);
        $chains = [];

        foreach ($this->dimensionsOf($attribute) as $key) {
            $chains[$key] = $this->registry->chain($key, $coordinate->get($key));
        }

        return $chains;
    }

    /**
     * The coordinates to read the attribute from, in order: the first with
     * a stored non-null value wins.
     *
     * @param  array<string, string>|Coordinate  $at
     * @return list<Coordinate>
     *
     * @throws AttributeNotDimensionalException
     * @throws InvalidCoordinateException
     * @throws DimensionNotFoundException
     * @throws InvalidDimensionException
     * @throws InvalidDimensionalModelException
     */
    public function candidates(string $attribute, array|Coordinate $at = []): array
    {
        $resolver = $this->resolverOf($attribute);
        $candidates = $this->registry->resolver($resolver)->candidates($this->chains($attribute, $at));

        if (! array_is_list($candidates)) {
            throw InvalidDimensionalModelException::invalidResolverResult($this->class, $attribute, $resolver);
        }

        foreach ($candidates as $candidate) {
            if (! $candidate instanceof Coordinate) {
                throw InvalidDimensionalModelException::invalidResolverResult($this->class, $attribute, $resolver);
            }
        }

        return $candidates;
    }

    /**
     * Whether a plain assignment may write the attribute (see ImplicitWrites).
     *
     * @throws AttributeNotDimensionalException
     */
    public function allowsImplicitWrites(string $attribute): bool
    {
        return ImplicitWrites::allowed(array_map($this->registry->get(...), $this->dimensionsOf($attribute)));
    }
}
