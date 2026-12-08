<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Tests\Fixtures\Models;

use Tipi\ContentDimensions\Attributes\FallbackOrder;

#[FallbackOrder(['locale', 'market'])]
class LocaleFirstWine extends Wine {}
