<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Tests\Fixtures\Models;

use Tipi\ContentDimensions\Tests\Fixtures\Attributes\Marketable;

/**
 * Replaces the parent's market list; keeps its locale list.
 */
#[Marketable(['volume', 'bottle', 'pressure'])]
class SparklingWine extends Wine {}
