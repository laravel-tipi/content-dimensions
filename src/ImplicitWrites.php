<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions;

use Tipi\ContentDimensions\Contracts\Dimension;

/**
 * The rule for plain assignments ($model->bottle_name = ...): allowed only
 * when every dimension of the attribute allows implicit writes. Otherwise
 * the write must name its coordinate ($model->at(market: ...)->...).
 */
final class ImplicitWrites
{
    /**
     * @param  iterable<Dimension>  $dimensions  The attribute's dimensions; none for a plain attribute.
     */
    public static function allowed(iterable $dimensions): bool
    {
        foreach ($dimensions as $dimension) {
            if (! $dimension->allowsImplicitWrites()) {
                return false;
            }
        }

        return true;
    }
}
