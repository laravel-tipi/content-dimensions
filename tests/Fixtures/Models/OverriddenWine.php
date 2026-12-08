<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Tests\Fixtures\Models;

use Tipi\ContentDimensions\Attributes\FallbackOrder;
use Tipi\ContentDimensions\Attributes\FallbackResolver;
use Tipi\ContentDimensions\Tests\Fixtures\Resolvers\ExactOnlyResolver;

#[FallbackOrder(['locale', 'market'], attributes: ['back_label'])]
#[FallbackResolver(ExactOnlyResolver::class, attributes: ['bottle'])]
class OverriddenWine extends Wine {}
