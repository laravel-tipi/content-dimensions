<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Benchmarks\Database;

use Illuminate\Database\Connection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;
use Tipi\ContentDimensions\Benchmarks\BenchCase;
use Tipi\ContentDimensions\Benchmarks\WineAttributes;
use Tipi\ContentDimensions\Config\VariantsConfig;
use Tipi\ContentDimensions\Variants\VariantRegistry;
use Tipi\ContentDimensions\Variants\VariantTable;

/**
 * The tables of one case, as an application would declare them:
 *
 * - the application's own: users, roles, permissions, sessions, cache,
 *   settings;
 * - the catalog: wines, brands, grape varieties (pivot with percentage),
 *   places (countries → regions → appellations), media (pivot by
 *   collection);
 * - the case's dimensional values: none (baseline: every attribute a
 *   column, the ones sorted or filtered on indexed), value tables (table),
 *   JSON columns (json: jsonb on PostgreSQL, as the package recommends) or
 *   the package's shared table (shared).
 */
final readonly class CatalogSchema
{
    private Builder $schema;

    public function __construct(private Connection $connection, private BenchCase $case)
    {
        $this->schema = $connection->getSchemaBuilder();
    }

    public function create(): void
    {
        $this->createApplicationTables();
        $this->createCatalogTables();

        match ($this->case->storage()) {
            BenchCase::Baseline, BenchCase::Json => null,
            BenchCase::Table => $this->createValueTables(),
            BenchCase::Shared => $this->createSharedTable(),
        };

        if ($this->case->hasVariants()) {
            $this->createVariantTables();
        }
    }

    /**
     * The variants case's tables, as the package's generated schemas declare
     * them (the benchmark builds them with the schema builder).
     */
    private function createVariantTables(): void
    {
        $config = app(VariantsConfig::class);

        $this->schema->create($config->dimensionValuesTable, static function (Blueprint $table): void {
            $table->id();
            $table->string('dimension', 64);
            $table->string('value', 191);
            $table->unique(['dimension', 'value'], 'tipi_dimension_values_unique');
        });

        foreach ($config->models as $model) {
            foreach (app(VariantRegistry::class)->layout($model)->tables as $variants) {
                $this->schema->create($variants->name, static function (Blueprint $table) use ($variants): void {
                    foreach ($variants->contextColumns() as $column) {
                        $table->unsignedBigInteger($column);
                    }

                    $table->unsignedBigInteger($variants->ownerColumn);

                    foreach ($variants->copied as $attribute => $column) {
                        $definition = match ($column->type) {
                            'string' => $table->string($attribute, (int) $column->length),
                            'decimal' => $table->decimal($attribute, (int) $column->precision, (int) $column->scale),
                            default => $table->{$column->type}($attribute),
                        };
                        $definition->nullable();
                    }

                    foreach ($variants->attributes as $attribute) {
                        $table->string(VariantTable::pointerColumn($attribute), VariantTable::POINTER_LENGTH)->nullable();
                    }

                    $table->primary($variants->primaryKey());
                    $table->index([$variants->ownerColumn], $variants->indexName('owner'));

                    foreach ($variants->indexed as $attribute) {
                        $table->index([...$variants->contextColumns(), $attribute, $variants->ownerColumn], $variants->indexName($attribute));
                    }

                    $table->foreign($variants->ownerColumn, $variants->indexName('owner_fk'))->references($variants->ownerKeyName)->on($variants->ownerTable)->cascadeOnDelete();
                });
            }
        }
    }

    public function drop(): void
    {
        $this->schema->dropAllTables();
    }

    private function createApplicationTables(): void
    {
        $this->schema->create('users', static function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->timestamp('email_verified_at')->nullable();
            $table->string('password');
            $table->rememberToken();
            $table->timestamps();
        });

        $this->schema->create('roles', static function (Blueprint $table): void {
            $table->id();
            $table->string('name')->unique();
            $table->timestamps();
        });

        $this->schema->create('permissions', static function (Blueprint $table): void {
            $table->id();
            $table->string('name')->unique();
            $table->timestamps();
        });

        $this->schema->create('role_user', static function (Blueprint $table): void {
            $table->foreignId('role_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->primary(['user_id', 'role_id']);
        });

        $this->schema->create('permission_role', static function (Blueprint $table): void {
            $table->foreignId('permission_id')->constrained()->cascadeOnDelete();
            $table->foreignId('role_id')->constrained()->cascadeOnDelete();
            $table->primary(['role_id', 'permission_id']);
        });

        $this->schema->create('sessions', static function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->foreignId('user_id')->nullable()->index();
            $table->string('ip_address', 45)->nullable();
            $table->text('user_agent')->nullable();
            $table->longText('payload');
            $table->integer('last_activity')->index();
        });

        $this->schema->create('cache', static function (Blueprint $table): void {
            $table->string('key')->primary();
            $table->mediumText('value');
            $table->integer('expiration')->index();
        });

        $this->schema->create('cache_locks', static function (Blueprint $table): void {
            $table->string('key')->primary();
            $table->string('owner');
            $table->integer('expiration')->index();
        });

        $this->schema->create('settings', static function (Blueprint $table): void {
            $table->id();
            $table->string('key')->unique();
            $table->json('value');
            $table->timestamps();
        });
    }

    private function createCatalogTables(): void
    {
        $dimensional = $this->case->isDimensional();

        foreach (['brands', 'grape_varieties'] as $name) {
            $this->schema->create($name, function (Blueprint $table) use ($dimensional): void {
                $table->id();
                $this->nameColumn($table, $dimensional);
                $table->timestamps();
            });
        }

        $this->schema->create('places', function (Blueprint $table) use ($dimensional): void {
            $table->id();
            $table->foreignId('parent_id')->nullable()->constrained('places');
            $this->nameColumn($table, $dimensional);
            $table->timestamps();
        });

        $this->schema->create('wines', function (Blueprint $table) use ($dimensional): void {
            $table->id();

            foreach ([...WineAttributes::STRINGS, ...WineAttributes::TEXTS, ...WineAttributes::INTEGERS] as $attribute) {
                if ($dimensional && WineAttributes::isDimensional($attribute)) {
                    if ($this->case->storage() === BenchCase::Json) {
                        $this->jsonColumn($table, $attribute);
                    }

                    continue;
                }

                match (WineAttributes::type($attribute)) {
                    'text' => $table->text($attribute)->nullable(),
                    'integer' => $table->integer($attribute)->nullable(),
                    default => $table->string($attribute)->nullable(),
                };
            }

            $table->boolean('is_featured')->default(false);
            $table->foreignId('brand_id')->constrained();
            $table->foreignId('region_id')->nullable()->constrained('places');
            $table->foreignId('region_of_appellation_id')->nullable()->constrained('places');

            foreach (WineAttributes::USERS as $user) {
                $table->foreignId($user)->nullable()->constrained('users');
            }

            foreach (WineAttributes::DATES as $date) {
                $table->timestamp($date)->nullable();
            }

            $table->timestamps();
            $table->softDeletes();

            // What the listings filter and sort on.
            $table->unique('slug');
            $table->index(['status', 'published_at']);
            $table->index('vintage');

            if (! $dimensional) {
                $table->index('name');
                $table->index('bottle_volume');
            }
        });

        $this->schema->create('grape_variety_wine', static function (Blueprint $table): void {
            $table->foreignId('wine_id')->constrained()->cascadeOnDelete();
            $table->foreignId('grape_variety_id')->constrained();
            $table->decimal('percentage', 5, 2);
            $table->primary(['wine_id', 'grape_variety_id']);
            $table->index('grape_variety_id');
        });

        $this->schema->create('media', static function (Blueprint $table): void {
            $table->id();
            $table->string('type', 16);
            $table->string('disk', 32);
            $table->string('path');
            $table->string('mime_type', 64);
            $table->unsignedBigInteger('size');
            $table->unsignedInteger('width')->nullable();
            $table->unsignedInteger('height')->nullable();
            $table->unsignedInteger('duration')->nullable();
            $table->timestamps();
        });

        // With the package, media vary by market: the pivot has a coordinate.
        $this->schema->create('media_wine', static function (Blueprint $table) use ($dimensional): void {
            $table->foreignId('wine_id')->constrained()->cascadeOnDelete();
            $table->foreignId('media_id')->constrained('media')->cascadeOnDelete();

            if ($dimensional) {
                $table->string('coordinate', 191);
            }

            $table->string('collection', 16);
            $table->unsignedInteger('sort_order');
            $table->primary($dimensional ? ['wine_id', 'coordinate', 'collection', 'media_id'] : ['wine_id', 'collection', 'media_id']);
            $table->index('media_id');
        });
    }

    /**
     * Table storage: one row per model and coordinate, a column per
     * dimensional attribute, a unique index on the foreign key and the
     * coordinate (the package's requirement), deleted with the model.
     */
    private function createValueTables(): void
    {
        foreach (['brand' => 'brands', 'grape_variety' => 'grape_varieties', 'place' => 'places'] as $owner => $parent) {
            $this->schema->create("{$owner}_dimensional_values", static function (Blueprint $table) use ($owner, $parent): void {
                $table->id();
                $table->foreignId("{$owner}_id")->constrained($parent)->cascadeOnDelete();
                $table->string('coordinate', 191);
                $table->string('name')->nullable();
                $table->timestamps();
                // Named: MySQL caps identifiers at 64 characters.
                $table->unique(["{$owner}_id", 'coordinate'], "{$owner}_values_coordinate_unique");
            });
        }

        $this->schema->create('wine_dimensional_values', static function (Blueprint $table): void {
            $table->id();
            $table->foreignId('wine_id')->constrained()->cascadeOnDelete();
            $table->string('coordinate', 191);

            foreach (WineAttributes::dimensional() as $attribute) {
                match (WineAttributes::type($attribute)) {
                    'text' => $table->text($attribute)->nullable(),
                    'integer' => $table->integer($attribute)->nullable(),
                    default => $table->string($attribute)->nullable(),
                };
            }

            $table->timestamps();
            $table->unique(['wine_id', 'coordinate']);
        });
    }

    /**
     * The package's shared table, as its schema declares it
     * (Schemas\IntegerKeyDimensionalValueSchema).
     */
    private function createSharedTable(): void
    {
        $this->schema->create('dimensional_values', static function (Blueprint $table): void {
            $table->id();
            $table->string('owner_type', 255);
            $table->unsignedBigInteger('owner_id');
            $table->string('attribute', 64);
            $table->string('coordinate', 255);
            $table->json('value');
            $table->timestamps();
            $table->unique(['owner_type', 'owner_id', 'attribute', 'coordinate'], 'tipi_dimensional_values_owner_unique');
        });
    }

    private function nameColumn(Blueprint $table, bool $dimensional): void
    {
        match (true) {
            ! $dimensional => $table->string('name')->index(),
            $this->case->storage() === BenchCase::Json => $this->jsonColumn($table, 'name'),
            default => null,
        };
    }

    private function jsonColumn(Blueprint $table, string $column): void
    {
        $this->connection->getDriverName() === 'pgsql'
            ? $table->jsonb($column)->nullable()
            : $table->json($column)->nullable();
    }
}
