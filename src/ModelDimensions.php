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
     * @param  array<string, class-string<CandidateResolver>>  $resolvers  Attribute or relation => resolver.
     * @param  array<string, non-empty-list<string>>  $relationDimensions  Relation => dimension keys in fallback order.
     */
    private function __construct(
        public string $class,
        private array $dimensions,
        private array $resolvers,
        private DimensionRegistry $registry,
        private array $relationDimensions = [],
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

        foreach ([...array_values($declaration->attributes), ...array_values($declaration->relations), ...$orders] as $keys) {
            foreach ($keys as $key) {
                if (! $registry->has($key)) {
                    throw InvalidDimensionalModelException::unknownDimension($class, $key, $registry->keys());
                }
            }
        }

        $dimensions = [];
        $relationDimensions = [];
        $resolvers = [];

        foreach (['attributes' => $declaration->attributes, 'relations' => $declaration->relations] as $kind => $declared) {
            foreach ($declared as $attribute => $keys) {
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

                $ordered = array_values(array_intersect($order, $keys));

                if ($ordered === []) {
                    throw InvalidDimensionalModelException::invalidDeclaration($class, "[{$attribute}] varies by no dimension");
                }

                if ($kind === 'attributes') {
                    $dimensions[$attribute] = $ordered;
                } else {
                    $relationDimensions[$attribute] = $ordered;
                }

                $resolvers[$attribute] = $declaration->attributeResolvers[$attribute]
                    ?? $declaration->resolver
                    ?? $registry->defaultResolver();
            }
        }

        return new self($class, $dimensions, $resolvers, $registry, $relationDimensions);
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
        return $this->coordinateOf($this->dimensionsOf($attribute), $at);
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
        return $this->writeCoordinateOf($attribute, $this->dimensionsOf($attribute), $at);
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
        return $this->chainsOf($this->dimensionsOf($attribute), $at);
    }

    /**
     * The coordinates to read the attribute from, in order: the first with
     * a stored non-null value wins.
     *
     * With $across, only those dimensions fall back: the others keep their
     * value, as if they had no fallbacks. Normalize it with fallbackOf().
     *
     * @param  array<string, string>|Coordinate  $at
     * @param  list<string>|null  $across  Every dimension when null.
     * @return non-empty-list<Coordinate>
     *
     * @throws AttributeNotDimensionalException
     * @throws InvalidCoordinateException
     * @throws DimensionNotFoundException
     * @throws InvalidDimensionException
     * @throws InvalidDimensionalModelException
     */
    public function candidates(string $attribute, array|Coordinate $at = [], ?array $across = null): array
    {
        return $this->candidatesOf($attribute, $this->dimensionsOf($attribute), $at, $across);
    }

    /**
     * A read's $fallback for the attribute: true (every dimension falls
     * back), false (none), or the dimensions that fall back, in the
     * attribute's fallback order. A list keeps only the dimensions the
     * attribute varies by, and becomes true when it names all of them and
     * false when it names none.
     *
     * @param  bool|list<string>  $fallback
     * @return bool|non-empty-list<string>
     *
     * @throws AttributeNotDimensionalException
     * @throws DimensionNotFoundException When the list names a dimension that isn't registered.
     */
    public function fallbackOf(string $attribute, bool|array $fallback): bool|array
    {
        $dimensions = $this->dimensionsOf($attribute);

        if (is_bool($fallback)) {
            return $fallback;
        }

        foreach ($fallback as $key) {
            if (! is_string($key) || ! $this->registry->has($key)) {
                throw new DimensionNotFoundException(is_string($key) ? $key : get_debug_type($key));
            }
        }

        $across = array_values(array_intersect($dimensions, $fallback));

        return match (count($across)) {
            0 => false,
            count($dimensions) => true,
            default => $across,
        };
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

    /*
     | Relations: the same, for dimensional relations.
     */

    /**
     * @return list<string>
     */
    public function relations(): array
    {
        return array_keys($this->relationDimensions);
    }

    public function isDimensionalRelation(string $relation): bool
    {
        return isset($this->relationDimensions[$relation]);
    }

    /**
     * The relation's dimensions in its fallback order.
     *
     * @return non-empty-list<string>
     *
     * @throws InvalidDimensionalModelException
     */
    public function relationDimensionsOf(string $relation): array
    {
        return $this->relationDimensions[$relation] ?? throw InvalidDimensionalModelException::relationNotDimensional($this->class, $relation);
    }

    /**
     * The coordinate the relation is read at: the given values for its
     * dimensions, the current values for the rest.
     *
     * @param  array<string, string>|Coordinate  $at
     */
    public function relationCoordinate(string $relation, array|Coordinate $at = []): Coordinate
    {
        return $this->coordinateOf($this->relationDimensionsOf($relation), $at);
    }

    /**
     * The coordinate a write of the relation targets: like attributes, it
     * must name every dimension that does not allow implicit writes.
     *
     * @param  array<string, string>|Coordinate  $at
     *
     * @throws ImplicitWriteNotAllowedException
     */
    public function relationWriteCoordinate(string $relation, array|Coordinate $at = []): Coordinate
    {
        return $this->writeCoordinateOf($relation, $this->relationDimensionsOf($relation), $at);
    }

    /**
     * The coordinates to read the relation from, in order: the first that
     * has related rows wins.
     *
     * @param  array<string, string>|Coordinate  $at
     * @return non-empty-list<Coordinate>
     */
    public function relationCandidates(string $relation, array|Coordinate $at = []): array
    {
        return $this->candidatesOf($relation, $this->relationDimensionsOf($relation), $at);
    }

    /**
     * @param  non-empty-list<string>  $keys
     * @param  array<string, string>|Coordinate  $at
     */
    private function coordinateOf(array $keys, array|Coordinate $at): Coordinate
    {
        $at = $this->registry->coordinate($at);
        $values = [];

        foreach ($keys as $key) {
            $values[$key] = $at->has($key) ? $at->get($key) : $this->registry->currentValue($key);
        }

        return Coordinate::of($values);
    }

    /**
     * @param  non-empty-list<string>  $keys
     * @param  array<string, string>|Coordinate  $at
     */
    private function writeCoordinateOf(string $name, array $keys, array|Coordinate $at): Coordinate
    {
        $at = $this->registry->coordinate($at);

        foreach ($keys as $key) {
            if (! $at->has($key) && ! $this->registry->get($key)->allowsImplicitWrites()) {
                throw new ImplicitWriteNotAllowedException($this->class, $name, $key);
            }
        }

        return $this->coordinateOf($keys, $at);
    }

    /**
     * @param  non-empty-list<string>  $keys
     * @param  array<string, string>|Coordinate  $at
     * @return array<string, non-empty-list<string>>
     */
    private function chainsOf(array $keys, array|Coordinate $at): array
    {
        $coordinate = $this->coordinateOf($keys, $at);
        $chains = [];

        foreach ($keys as $key) {
            $chains[$key] = $this->registry->chain($key, $coordinate->get($key));
        }

        return $chains;
    }

    /**
     * @param  non-empty-list<string>  $keys
     * @param  array<string, string>|Coordinate  $at
     * @param  list<string>|null  $across
     * @return non-empty-list<Coordinate>
     */
    private function candidatesOf(string $name, array $keys, array|Coordinate $at, ?array $across = null): array
    {
        $resolver = $this->resolvers[$name];
        $chains = $this->chainsOf($keys, $at);

        if ($across !== null) {
            foreach ($chains as $key => $chain) {
                if (! in_array($key, $across, true)) {
                    $chains[$key] = [$chain[0]];
                }
            }
        }

        $candidates = $this->registry->resolver($resolver)->candidates($chains);

        if (! array_is_list($candidates) || $candidates === []) {
            throw InvalidDimensionalModelException::invalidResolverResult($this->class, $name, $resolver);
        }

        foreach ($candidates as $candidate) {
            if (! $candidate instanceof Coordinate) {
                throw InvalidDimensionalModelException::invalidResolverResult($this->class, $name, $resolver);
            }
        }

        return $candidates;
    }
}
