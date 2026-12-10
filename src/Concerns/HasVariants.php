<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Concerns;

use Illuminate\Database\Eloquent\Model;
use Tipi\ContentDimensions\Variants\VariantScope;

/**
 * Resolved variants for a dimensional model: for every served context, what
 * a read there shows is stored (fallback already applied), so reads and
 * queries use ordinary indexed columns. List the model in
 * tipi.content-dimensions.variants.models; its tables are declared with
 * laravel-tipi/db-schema.
 *
 * - Saves update the variants in the same transaction; a model deleted
 *   for good loses them.
 * - Models a query fetched together read each value at the coordinate
 *   their variant names, with no fallback: their variants load together,
 *   at the first read. A model fetched alone resolves its loaded values,
 *   which costs less than loading its variant.
 * - A model exists only where it has its #[Required] attributes.
 * - whereDimensional(), whereDimensionalIn(), orderByDimensional() and the
 *   like (with fallback) compare copied attributes (#[Indexed],
 *   #[Copied]) by their variant column, using its index.
 *
 * Reads at a context that isn't served throw UnservedContextException,
 * unless variants.unserved is "resolve".
 *
 * @mixin Model
 */
trait HasVariants
{
    public static function bootHasVariants(): void
    {
        static::addGlobalScope(new VariantScope);
    }
}
