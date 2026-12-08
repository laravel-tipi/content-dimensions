<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Tests\Fixtures\Attributes;

use Attribute;
use Tipi\ContentDimensions\Attributes\Dimensional;

#[Attribute(Attribute::TARGET_CLASS)]
final readonly class Marketable extends Dimensional
{
    /**
     * @param  list<string>  $attributes
     */
    public function __construct(array $attributes)
    {
        parent::__construct('market', $attributes);
    }
}
