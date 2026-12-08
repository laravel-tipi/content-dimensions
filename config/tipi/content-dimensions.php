<?php

declare(strict_types=1);

use Tipi\ContentDimensions\Resolvers\NestedCandidateResolver;

/*
|--------------------------------------------------------------------------
| Tipi Content Dimensions
|--------------------------------------------------------------------------
|
| Published to config/tipi/content-dimensions.php and read under the
| "tipi.content-dimensions" key.
|
*/

return [

    /*
    |--------------------------------------------------------------------------
    | Dimensions
    |--------------------------------------------------------------------------
    |
    | Classes implementing Contracts\Dimension, resolved from the container.
    | Packages may also register dimensions of their own with
    | DimensionRegistry::register().
    |
    */

    'dimensions' => [],

    /*
    |--------------------------------------------------------------------------
    | Fallback Order
    |--------------------------------------------------------------------------
    |
    | The order in which dimensions give way when no value is stored at the
    | current coordinate, first gives way first. ['market', 'locale'] tries
    | every market in the current locale before falling back to another
    | locale. It must list every registered dimension exactly once; null
    | uses the order in which the dimensions are registered.
    |
    | Classes override it with #[FallbackOrder], for all or some attributes.
    |
    */

    'fallback_order' => null,

    /*
    |--------------------------------------------------------------------------
    | Candidate Resolver
    |--------------------------------------------------------------------------
    |
    | Turns the fallback chains into the ordered coordinates a read tries.
    | Must implement Contracts\CandidateResolver. Classes override it with
    | #[FallbackResolver].
    |
    */

    'resolver' => NestedCandidateResolver::class,

];
