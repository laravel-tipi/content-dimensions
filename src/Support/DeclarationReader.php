<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Support;

use Illuminate\Database\Eloquent\Relations\Relation;
use ReflectionAttribute;
use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;
use Tipi\ContentDimensions\Attributes\Dimensional;
use Tipi\ContentDimensions\Attributes\FallbackOrder;
use Tipi\ContentDimensions\Attributes\FallbackResolver;
use Tipi\ContentDimensions\Contracts\CandidateResolver;
use Tipi\ContentDimensions\Coordinate;
use Tipi\ContentDimensions\Exceptions\InvalidDimensionalModelException;

/**
 * Reads and caches the declarations of a class, once per class:
 *
 * - #[Dimensional] attributes (and attributes extending it), on the class
 *   and its parents; a class that declares a dimension replaces its
 *   parents' list for that dimension;
 * - the static dimensionalAttributes() method (attribute => dimension
 *   keys), inherited like any method;
 * - #[FallbackOrder] and #[FallbackResolver], the closest class winning
 *   for the class level and for each attribute.
 *
 * An attribute is declared in one form only: listing it both in a
 * #[Dimensional] attribute and in dimensionalAttributes() is a conflict.
 *
 * A declared name that is a relation method of the class (a public method
 * whose return type is a Relation) declares a dimensional relation, not
 * an attribute.
 *
 * @internal
 */
final class DeclarationReader
{
    public const string METHOD = 'dimensionalAttributes';

    /**
     * @var array<class-string, Declaration>
     */
    private static array $declarations = [];

    /**
     * @param  class-string  $class
     *
     * @throws InvalidDimensionalModelException
     */
    public static function of(string $class): Declaration
    {
        return self::$declarations[$class] ??= self::read($class);
    }

    /**
     * @param  class-string  $class
     */
    private static function read(string $class): Declaration
    {
        $byDimension = [];
        $order = null;
        $attributeOrders = [];
        $resolver = null;
        $attributeResolvers = [];

        foreach (self::lineage($class) as $reflection) {
            $byDimension = [...$byDimension, ...self::readDimensional($class, $reflection)];

            [$classOrder, $orders] = self::readOverrides(
                $class,
                $reflection->getAttributes(FallbackOrder::class),
                'FallbackOrder',
                static fn (FallbackOrder $attribute): array => self::order($class, $attribute->order),
            );
            $order = $classOrder ?? $order;
            $attributeOrders = [...$attributeOrders, ...$orders];

            [$classResolver, $resolvers] = self::readOverrides(
                $class,
                $reflection->getAttributes(FallbackResolver::class),
                'FallbackResolver',
                static fn (FallbackResolver $attribute): string => self::resolver($class, $attribute->resolver),
            );
            $resolver = $classResolver ?? $resolver;
            $attributeResolvers = [...$attributeResolvers, ...$resolvers];
        }

        $attributes = [];

        foreach ($byDimension as $dimension => $names) {
            foreach ($names as $name) {
                $attributes[$name][] = $dimension;
            }
        }

        foreach (self::readMethod($class) as $name => $dimensions) {
            if (isset($attributes[$name])) {
                throw InvalidDimensionalModelException::invalidDeclaration(
                    $class,
                    "[{$name}] is declared both by ".self::METHOD.'() and by #[Dimensional] attributes; declare it in one of them',
                );
            }

            $attributes[$name] = $dimensions;
        }

        if ($attributes === []) {
            throw InvalidDimensionalModelException::missingDeclaration($class);
        }

        $relations = [];

        foreach ($attributes as $name => $dimensions) {
            if (self::isRelationMethod($class, $name)) {
                $relations[$name] = $dimensions;
                unset($attributes[$name]);
            }
        }

        foreach ([...array_keys($attributeOrders), ...array_keys($attributeResolvers)] as $name) {
            if (! isset($attributes[$name]) && ! isset($relations[$name])) {
                throw InvalidDimensionalModelException::invalidDeclaration(
                    $class,
                    "a fallback override names [{$name}], which does not vary by any dimension",
                );
            }
        }

        return new Declaration($attributes, $order, $attributeOrders, $resolver, $attributeResolvers, $relations);
    }

    /**
     * The class and its parents, root first.
     *
     * @param  class-string  $class
     * @return list<ReflectionClass<object>>
     */
    private static function lineage(string $class): array
    {
        $lineage = [];

        for ($reflection = new ReflectionClass($class); $reflection !== false; $reflection = $reflection->getParentClass()) {
            array_unshift($lineage, $reflection);
        }

        return $lineage;
    }

    /**
     * @param  class-string  $class
     * @param  ReflectionClass<object>  $reflection
     * @return array<string, non-empty-list<string>> Dimension => attributes declared by this class itself.
     */
    private static function readDimensional(string $class, ReflectionClass $reflection): array
    {
        $declared = [];

        foreach ($reflection->getAttributes(Dimensional::class, ReflectionAttribute::IS_INSTANCEOF) as $attribute) {
            $instance = $attribute->newInstance();
            $dimension = $instance->dimension;

            if (! Coordinate::isValidKey($dimension)) {
                throw InvalidDimensionalModelException::invalidDeclaration($class, "[{$dimension}] is not a valid dimension key");
            }

            if (isset($declared[$dimension])) {
                throw InvalidDimensionalModelException::invalidDeclaration(
                    $class,
                    "dimension [{$dimension}] is declared twice on [{$reflection->getName()}]",
                );
            }

            $declared[$dimension] = self::attributeList($class, $instance->attributes, "the [{$dimension}] declaration");
        }

        return $declared;
    }

    /**
     * Class-level and attribute-level overrides declared by one class.
     *
     * @template TAttribute of FallbackOrder|FallbackResolver
     * @template TValue
     *
     * @param  class-string  $class
     * @param  list<ReflectionAttribute<TAttribute>>  $attributes
     * @param  callable(TAttribute): TValue  $value
     * @return array{TValue|null, array<string, TValue>}
     */
    private static function readOverrides(string $class, array $attributes, string $name, callable $value): array
    {
        $classLevel = null;
        $attributeLevel = [];

        foreach ($attributes as $attribute) {
            $instance = $attribute->newInstance();
            $resolved = $value($instance);

            if ($instance->attributes === null) {
                if ($classLevel !== null) {
                    throw InvalidDimensionalModelException::invalidDeclaration($class, "the class-level #[{$name}] is declared twice");
                }

                $classLevel = $resolved;

                continue;
            }

            foreach (self::attributeList($class, $instance->attributes, "#[{$name}]") as $attributeName) {
                if (isset($attributeLevel[$attributeName])) {
                    throw InvalidDimensionalModelException::invalidDeclaration($class, "#[{$name}] is declared twice for [{$attributeName}]");
                }

                $attributeLevel[$attributeName] = $resolved;
            }
        }

        return [$classLevel, $attributeLevel];
    }

    /**
     * @param  class-string  $class
     * @return array<string, non-empty-list<string>>
     */
    private static function readMethod(string $class): array
    {
        if (! method_exists($class, self::METHOD)) {
            return [];
        }

        $method = new ReflectionMethod($class, self::METHOD);

        if (! $method->isStatic() || ! $method->isPublic()) {
            throw InvalidDimensionalModelException::invalidDeclaration($class, self::METHOD.'() must be public and static');
        }

        $declared = $method->invoke(null);

        if (! is_array($declared)) {
            throw InvalidDimensionalModelException::invalidDeclaration($class, self::METHOD.'() must return an array of attribute => dimension keys');
        }

        $attributes = [];

        foreach ($declared as $name => $dimensions) {
            if (! is_string($name) || ! self::isAttributeName($name)) {
                throw InvalidDimensionalModelException::invalidDeclaration($class, self::METHOD.'() must be keyed by attribute (column) names');
            }

            $attributes[$name] = self::dimensionList($class, $dimensions, "[{$name}] in ".self::METHOD.'()');
        }

        return $attributes;
    }

    /**
     * @param  class-string  $class
     * @return non-empty-list<string>
     */
    private static function attributeList(string $class, mixed $attributes, string $where): array
    {
        if (! is_array($attributes) || ! array_is_list($attributes) || $attributes === []) {
            throw InvalidDimensionalModelException::invalidDeclaration($class, "the attribute list of {$where} must be a non-empty list");
        }

        foreach ($attributes as $attribute) {
            if (! is_string($attribute) || ! self::isAttributeName($attribute)) {
                throw InvalidDimensionalModelException::invalidDeclaration($class, "attribute names in {$where} must be non-empty column names");
            }
        }

        if (count(array_unique($attributes)) !== count($attributes)) {
            throw InvalidDimensionalModelException::invalidDeclaration($class, "{$where} lists an attribute twice");
        }

        return $attributes;
    }

    /**
     * @param  class-string  $class
     * @return non-empty-list<string>
     */
    private static function dimensionList(string $class, mixed $dimensions, string $where): array
    {
        if (! is_array($dimensions) || ! array_is_list($dimensions) || $dimensions === []) {
            throw InvalidDimensionalModelException::invalidDeclaration($class, "{$where} must be a non-empty list of dimension keys");
        }

        foreach ($dimensions as $dimension) {
            if (! is_string($dimension) || ! Coordinate::isValidKey($dimension)) {
                throw InvalidDimensionalModelException::invalidDeclaration($class, "{$where} must be a non-empty list of dimension keys");
            }
        }

        if (count(array_unique($dimensions)) !== count($dimensions)) {
            throw InvalidDimensionalModelException::invalidDeclaration($class, "{$where} lists a dimension twice");
        }

        return $dimensions;
    }

    /**
     * @param  class-string  $class
     * @return non-empty-list<string>
     */
    private static function order(string $class, mixed $order): array
    {
        return self::dimensionList($class, $order, '#[FallbackOrder]');
    }

    /**
     * @param  class-string  $class
     * @return class-string<CandidateResolver>
     */
    private static function resolver(string $class, string $resolver): string
    {
        if (! is_a($resolver, CandidateResolver::class, true)) {
            throw InvalidDimensionalModelException::invalidDeclaration(
                $class,
                '#[FallbackResolver] must name a class implementing ['.CandidateResolver::class."], [{$resolver}] given",
            );
        }

        return $resolver;
    }

    /**
     * @param  class-string  $class
     */
    private static function isRelationMethod(string $class, string $name): bool
    {
        if (! method_exists($class, $name)) {
            return false;
        }

        $method = new ReflectionMethod($class, $name);
        $type = $method->getReturnType();

        return $method->isPublic()
            && ! $method->isStatic()
            && $type instanceof ReflectionNamedType
            && ! $type->isBuiltin()
            && is_a($type->getName(), Relation::class, true);
    }

    private static function isAttributeName(string $name): bool
    {
        return $name !== '' && ! str_contains($name, '->') && ! str_contains($name, '.');
    }
}
