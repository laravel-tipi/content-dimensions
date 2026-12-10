<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Exceptions;

use RuntimeException;

/**
 * A HasVariants model was read or queried at a context the application
 * doesn't serve (tipi.content-dimensions.variants.served). Set
 * variants.unserved to "resolve" to resolve such reads at read time.
 */
final class UnservedContextException extends RuntimeException implements ContentDimensionsException
{
    public function __construct(
        public readonly string $model,
        public readonly string $dimension,
        public readonly string $value,
    ) {
        parent::__construct(sprintf(
            'Model [%s] has no variants at [%s: %s]: the value is not served (tipi.content-dimensions.variants.served).',
            $model,
            $dimension,
            $value,
        ));
    }
}
