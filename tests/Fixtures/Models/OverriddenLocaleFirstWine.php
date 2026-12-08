<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Tests\Fixtures\Models;

use Tipi\ContentDimensions\Attributes\FallbackOrder;

/**
 * Locale first for the class (inherited), market first for bottle_name.
 */
#[FallbackOrder(['market', 'locale'], attributes: ['bottle_name'])]
class OverriddenLocaleFirstWine extends LocaleFirstWine {}
