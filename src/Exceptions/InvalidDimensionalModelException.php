<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Exceptions;

use LogicException;
use Tipi\ContentDimensions\Attributes\Dimensional;

/**
 * A class does not declare its dimensional attributes correctly.
 */
final class InvalidDimensionalModelException extends LogicException implements ContentDimensionsException
{
    public static function missingDeclaration(string $class): self
    {
        return new self(sprintf(
            'Class [%s] does not declare any dimensional attributes. Add #[%s(...)] (or an attribute extending it) to the class, or define a static dimensionalAttributes() method.',
            $class,
            Dimensional::class,
        ));
    }

    public static function invalidDeclaration(string $class, string $reason): self
    {
        return new self("Invalid dimensional attributes on [{$class}]: {$reason}.");
    }

    /**
     * @param  list<string>  $registered
     */
    public static function unknownDimension(string $class, string $dimension, array $registered): self
    {
        return new self(sprintf(
            'Invalid dimensional attributes on [%s]: dimension [%s] is not registered (registered: [%s]).',
            $class,
            $dimension,
            implode(', ', $registered),
        ));
    }

    public static function missingValueModel(string $model, string $valueModel): self
    {
        return new self(sprintf(
            'Model [%s] stores dimensional values in a table, but [%s] does not exist. Create it, or define a dimensionalValues() HasMany relation on the model.',
            $model,
            $valueModel,
        ));
    }

    public static function connectionMismatch(string $model, string $related, string $connection, string $relatedConnection): self
    {
        return new self(sprintf(
            'Model [%s] is on the [%s] connection, but its dimensional value rows ([%s]) are on [%s]. Both must use one connection, so they are written in one transaction.',
            $model,
            $connection,
            $related,
            $relatedConnection,
        ));
    }

    public static function unsupportedKey(string $model, string $reason): self
    {
        return new self("Model [{$model}] cannot use the shared dimensional values table: {$reason}. See [tipi.content-dimensions.polymorphic.key_type].");
    }

    public static function invalidResolverResult(string $class, string $attribute, string $resolver): self
    {
        return new self("Candidate resolver [{$resolver}] must return a non-empty list of coordinates (attribute [{$attribute}] of [{$class}]).");
    }

    public static function relationNotDimensional(string $class, string $relation): self
    {
        return new self("Relation [{$relation}] of [{$class}] is not dimensional: declare it with #[Dimensional], like attributes, and give the method a Relation return type.");
    }

    public static function relationMismatch(string $class, string $relation, string $reason): self
    {
        return new self("Relation [{$relation}] of [{$class}]: {$reason}.");
    }
}
