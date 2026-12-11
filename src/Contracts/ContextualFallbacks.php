<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Contracts;

/**
 * Optional for a Dimension whose fallbacks may differ by where a read
 * happens (an admin panel falling back to another language than the
 * site). Variants resolve fallback when content is written, so they can't
 * follow such fallbacks: content-dimensions:status warns about models with
 * variants that use one.
 */
interface ContextualFallbacks
{
    public function fallbacksDependOnContext(): bool;
}
