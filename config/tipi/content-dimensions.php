<?php

declare(strict_types=1);

use Tipi\ContentDimensions\Models\DimensionalValue;
use Tipi\ContentDimensions\Resolvers\NestedCandidateResolver;

/*
|--------------------------------------------------------------------------
| Tipi Content Dimensions
|--------------------------------------------------------------------------
|
| Published to config/tipi/content-dimensions.php and read under the
| "tipi.content-dimensions" key. The "shared" and "polymorphic" groups may
| be overridden partially: keys left out keep the package defaults.
|
| Table storage (HasTableDimensions) and JSON storage (HasJsonDimensions)
| use your own tables and columns and need nothing here. Shared storage
| (HasSharedTableDimensions) uses the package's table, configured below.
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

    /*
    |--------------------------------------------------------------------------
    | Shared Table Storage
    |--------------------------------------------------------------------------
    |
    | Used by models with the HasSharedTableDimensions trait: one table for
    | every model, one row per model, attribute and coordinate, the value as
    | JSON.
    |
    | "model" must extend the package's DimensionalValue model. Its table and
    | connection are the table and connection the package reads, writes and
    | declares; extend the model to change them.
    |
    | "register_schema": set it to true when you use shared storage, so the
    | package declares the table with laravel-tipi/db-schema and
    | "php artisan schema:generate" creates it. Leave it false when you
    | declare the table with a schema of your own
    | (Schemas\DimensionalValueColumns).
    |
    */

    'shared' => [
        'register_schema' => false,

        'model' => DimensionalValue::class,
    ],

    /*
    |--------------------------------------------------------------------------
    | Polymorphic Keys
    |--------------------------------------------------------------------------
    |
    | "key_type" is the type of the shared table's owner_id column: "int",
    | "uuid", "ulid", or "string" when the models using it mix key types.
    | Null follows Laravel's default morph key type (Schema::morphUsingUuids()
    | / morphUsingUlids()).
    |
    | The schema and the relations both read it: change it only together with
    | the column (php artisan schema:generate).
    |
    */

    'polymorphic' => [
        'key_type' => null,
    ],

    /*
    |--------------------------------------------------------------------------
    | Resolved Variants
    |--------------------------------------------------------------------------
    |
    | Models with the HasVariants trait store, for every context the
    | application serves, what a read there shows (fallback already
    | applied), so reads and queries use ordinary indexed columns.
    |
    | "models": the models with HasVariants. Their variants tables are
    | declared with laravel-tipi/db-schema from their declarations, so
    | "php artisan schema:generate" creates and changes them.
    |
    | "served": the values of each dimension the application serves, such
    | as ['market' => ['global', 'russia'], 'locale' => ['en', 'ka']].
    | Variants exist for these only; after changing them (or a fallback
    | chain), run "php artisan content-dimensions:rebuild".
    |
    | "unserved": a read at a context that isn't served either throws
    | ("throw") or resolves the fallback at read time ("resolve").
    |
    | "schema_path": where the generated schema classes are written (null:
    | storage/framework/tipi-schemas). They are regenerated from the
    | declarations; never edit or commit them.
    |
    | "php artisan content-dimensions:status" tells whether each model's
    | variants match its current structure (run it when deploying); a
    | rebuild records the structure in "states_table".
    |
    */

    'variants' => [
        'models' => [],

        'served' => [],

        'unserved' => 'throw',

        'schema_path' => null,

        'dimension_values_table' => 'tipi_dimension_values',

        'states_table' => 'tipi_variant_states',
    ],

];
