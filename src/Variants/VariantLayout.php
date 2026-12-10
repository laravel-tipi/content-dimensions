<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Variants;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use ReflectionClass;
use Tipi\ContentDimensions\Attributes\Copied;
use Tipi\ContentDimensions\Attributes\Indexed;
use Tipi\ContentDimensions\Attributes\Required;
use Tipi\ContentDimensions\Concerns\HasVariants;
use Tipi\ContentDimensions\Config\VariantsConfig;
use Tipi\ContentDimensions\Contracts\DimensionalModel;
use Tipi\ContentDimensions\Exceptions\InvalidDimensionalModelException;
use Tipi\ContentDimensions\ModelDimensions;

/**
 * A HasVariants model's variants tables, derived from its declarations:
 * one table per dimension set: a pointer for every attribute, and the
 * value of those copied for queries (#[Indexed], #[Copied]).
 *
 * @internal
 */
final readonly class VariantLayout
{
    /**
     * @param  class-string<Model>  $class
     * @param  array<string, VariantTable>  $tables  Dimension set => table.
     * @param  array<string, string>  $sets  Attribute => its dimension set.
     */
    private function __construct(
        public string $class,
        public array $tables,
        private array $sets,
    ) {}

    /**
     * @param  class-string<Model>  $class
     *
     * @throws InvalidDimensionalModelException
     */
    public static function resolve(string $class, ModelDimensions $dimensions, VariantsConfig $config): self
    {
        if (! is_subclass_of($class, DimensionalModel::class) || ! isset(class_uses_recursive($class)[HasVariants::class])) {
            throw InvalidDimensionalModelException::invalidDeclaration($class, 'variants need a dimensional model with the HasVariants trait');
        }

        /** @var Model&DimensionalModel $model */
        $model = new $class;
        $declared = self::read($class);
        $attributes = $dimensions->attributes();

        foreach (['Indexed' => $declared['Indexed'], 'Copied' => $declared['Copied'], 'Required' => $declared['Required']] as $kind => $names) {
            foreach ($names as $name) {
                if (! in_array($name, $attributes, true)) {
                    throw InvalidDimensionalModelException::invalidDeclaration($class, "#[{$kind}] names [{$name}], which is not a dimensional attribute");
                }
            }
        }

        $casts = [...$declared['casts']];
        $copiedNames = array_values(array_unique([...$declared['Indexed'], ...$declared['Copied']]));
        $grouped = [];
        $sets = [];

        foreach ($attributes as $attribute) {
            $keys = $dimensions->dimensionsOf($attribute);
            sort($keys);

            foreach ($keys as $key) {
                if (! isset($config->served[$key])) {
                    throw InvalidDimensionalModelException::invalidDeclaration($class, "[{$attribute}] varies by [{$key}], which has no served values (tipi.content-dimensions.variants.served)");
                }
            }

            $set = implode(',', $keys);
            $grouped[$set]['dimensions'] = $keys;
            $grouped[$set]['attributes'][] = $attribute;
            $sets[$attribute] = $set;

            if (in_array($attribute, $copiedNames, true)) {
                $cast = $casts[$attribute] ?? (method_exists($model, 'dimensionalCastOf') ? $model->dimensionalCastOf($attribute) : null);
                $column = VariantColumn::forCast($cast);

                if ($column === null) {
                    throw InvalidDimensionalModelException::invalidDeclaration($class, "[{$attribute}] is cast to [{$cast}], whose values can't be copied into a column: leave it out of #[Indexed] and #[Copied], or give it a scalar cast there");
                }

                $grouped[$set]['copied'][$attribute] = $column;
            }
        }

        $base = Str::singular($model->getTable());
        $owner = $model->getForeignKey();

        if ($owner === '') {
            throw InvalidDimensionalModelException::invalidDeclaration($class, 'its foreign key name is empty');
        }
        $tables = [];

        ksort($grouped);

        foreach ($grouped as $set => $group) {
            $name = $base.'_'.implode('_', $group['dimensions']).'_variants';

            if (strlen($name) > 64) {
                throw InvalidDimensionalModelException::invalidDeclaration($class, "its variants table name [{$name}] is longer than the 64 characters databases allow: it is the singular of the model's table, its dimensions and \"variants\"; use a shorter table name");
            }

            $tables[$set] = new VariantTable(
                name: $name,
                connection: $model->getConnectionName(),
                ownerColumn: $owner,
                ownerKey: OwnerKey::of($model),
                ownerTable: $model->getTable(),
                ownerKeyName: $model->getKeyName(),
                dimensions: $group['dimensions'],
                attributes: $group['attributes'],
                copied: $group['copied'] ?? [],
                indexed: array_values(array_intersect($declared['Indexed'], $group['attributes'])),
                required: array_values(array_intersect($declared['Required'], $group['attributes'])),
            );
        }

        return new self($class, $tables, $sets);
    }

    /**
     * The table holding the attribute.
     */
    public function tableOf(string $attribute): VariantTable
    {
        return $this->tables[$this->sets[$attribute]];
    }

    /**
     * The tables whose attributes a model must have to exist at a context.
     *
     * @return list<VariantTable>
     */
    public function requiredTables(): array
    {
        return array_values(array_filter($this->tables, static fn (VariantTable $table): bool => $table->required !== []));
    }

    /**
     * #[Indexed], #[Copied] and #[Required] of the class and its parents,
     * and the casts given in #[Indexed] and #[Copied].
     *
     * @param  class-string  $class
     * @return array{Indexed: list<string>, Copied: list<string>, Required: list<string>, casts: array<string, string>}
     */
    private static function read(string $class): array
    {
        $declared = ['Indexed' => [], 'Copied' => [], 'Required' => []];
        $casts = [];

        for ($reflection = new ReflectionClass($class); $reflection !== false; $reflection = $reflection->getParentClass()) {
            foreach (['Indexed' => Indexed::class, 'Copied' => Copied::class, 'Required' => Required::class] as $kind => $attribute) {
                foreach ($reflection->getAttributes($attribute) as $found) {
                    foreach ($found->newInstance()->attributes as $key => $value) {
                        $name = is_int($key) ? $value : $key;

                        if ($attribute === Required::class && ! is_int($key)) {
                            throw InvalidDimensionalModelException::invalidDeclaration($class, '#[Required] must list attribute names');
                        }

                        if (! is_string($name) || ! is_string($value)) {
                            throw InvalidDimensionalModelException::invalidDeclaration($class, "#[{$kind}] must list attribute names, or names => casts");
                        }

                        $declared[$kind][] = $name;

                        if (! is_int($key)) {
                            $casts[$name] ??= $value;
                        }
                    }
                }
            }
        }

        return [...array_map(static fn (array $names): array => array_values(array_unique($names)), $declared), 'casts' => $casts];
    }
}
