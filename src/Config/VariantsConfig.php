<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Config;

use Illuminate\Database\Eloquent\Model;
use Tipi\ContentDimensions\Concerns\ValidatesConfiguration;
use Tipi\ContentDimensions\Coordinate;
use Tipi\ContentDimensions\Exceptions\InvalidContentDimensionsConfigurationException;

/**
 * Resolved variants (tipi.content-dimensions.variants): the contexts the
 * application serves, and the models whose reads use variants.
 */
final readonly class VariantsConfig
{
    use ValidatesConfiguration;

    private const array KEYS = ['models', 'served', 'unserved', 'schema_path', 'dimension_values_table', 'states_table'];

    /**
     * @param  list<class-string<Model>>  $models  Models with HasVariants, whose tables are declared with laravel-tipi/db-schema.
     * @param  array<string, non-empty-list<string>>  $served  Dimension key => the values the application serves.
     * @param  'throw'|'resolve'  $unserved  A read at a context that isn't served: throw, or resolve the fallback at read time.
     * @param  string|null  $schemaPath  Where the generated schema classes go (null: storage/framework/tipi-schemas).
     */
    private function __construct(
        public array $models,
        public array $served,
        public string $unserved,
        public ?string $schemaPath,
        public string $dimensionValuesTable,
        public string $statesTable,
    ) {}

    /**
     * @param  array<array-key, mixed>  $config
     *
     * @throws InvalidContentDimensionsConfigurationException
     */
    public static function fromArray(array $config): self
    {
        self::assertKnownKeys($config, 'variants', self::KEYS);

        $unserved = $config['unserved'] ?? null;

        if (! in_array($unserved, ['throw', 'resolve'], true)) {
            throw InvalidContentDimensionsConfigurationException::invalid('variants.unserved', '"throw" or "resolve"', $unserved);
        }

        $schemaPath = $config['schema_path'] ?? null;

        if ($schemaPath !== null && (! is_string($schemaPath) || $schemaPath === '')) {
            throw InvalidContentDimensionsConfigurationException::invalid('variants.schema_path', 'a directory or null', $schemaPath);
        }

        foreach (['dimension_values_table', 'states_table'] as $key) {
            $table = $config[$key] ?? null;

            if (! is_string($table) || preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $table) !== 1) {
                throw InvalidContentDimensionsConfigurationException::invalid("variants.{$key}", 'a table name', $table);
            }
        }

        return new self(
            models: self::models($config['models'] ?? null),
            served: self::served($config['served'] ?? null),
            unserved: $unserved,
            schemaPath: $schemaPath,
            dimensionValuesTable: $config['dimension_values_table'],
            statesTable: $config['states_table'],
        );
    }

    /**
     * Whether the dimension's value is served.
     */
    public function serves(string $dimension, string $value): bool
    {
        return in_array($value, $this->served[$dimension] ?? [], true);
    }

    /**
     * @return list<class-string<Model>>
     */
    private static function models(mixed $value): array
    {
        if (! is_array($value) || ! array_is_list($value)) {
            throw InvalidContentDimensionsConfigurationException::invalid('variants.models', 'a list of model classes', $value);
        }

        $models = [];

        foreach ($value as $index => $class) {
            $class = self::subclassOf($class, "variants.models.{$index}", Model::class);

            if (in_array($class, $models, true)) {
                throw InvalidContentDimensionsConfigurationException::invalid("variants.models.{$index}", 'each model once', $class);
            }

            $models[] = $class;
        }

        return $models;
    }

    /**
     * @return array<string, non-empty-list<string>>
     */
    private static function served(mixed $value): array
    {
        if (! is_array($value) || ($value !== [] && array_is_list($value))) {
            throw InvalidContentDimensionsConfigurationException::invalid('variants.served', 'dimension keys => lists of values', $value);
        }

        $served = [];

        foreach ($value as $dimension => $values) {
            if (! is_string($dimension) || ! Coordinate::isValidKey($dimension)) {
                throw InvalidContentDimensionsConfigurationException::invalid('variants.served', 'dimension keys => lists of values', $dimension);
            }

            if (! is_array($values) || ! array_is_list($values) || $values === []) {
                throw InvalidContentDimensionsConfigurationException::invalid("variants.served.{$dimension}", 'a non-empty list of values', $values);
            }

            foreach ($values as $index => $servedValue) {
                if (! is_string($servedValue) || ! Coordinate::isValidValue($servedValue)) {
                    throw InvalidContentDimensionsConfigurationException::invalid("variants.served.{$dimension}.{$index}", 'a dimension value', $servedValue);
                }
            }

            if (count(array_unique($values)) !== count($values)) {
                throw InvalidContentDimensionsConfigurationException::invalid("variants.served.{$dimension}", 'each value once', $values);
            }

            $served[$dimension] = $values;
        }

        return $served;
    }
}
