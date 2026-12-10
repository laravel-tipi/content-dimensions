<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Variants;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Date;
use Tipi\ContentDimensions\Config\VariantsConfig;
use Tipi\ContentDimensions\Coordinate;
use Tipi\ContentDimensions\DimensionRegistry;

/**
 * Whether a model's variants match its current structure: its variants
 * tables, the served values, and the coordinates every attribute's read
 * tries at every served context (so a changed fallback chain, fallback
 * order or resolver counts). A rebuild records the structure.
 *
 * @internal
 */
final readonly class VariantStates
{
    public const string CURRENT = 'current';

    public const string STALE = 'stale';

    public const string UNRECORDED = 'unrecorded';

    public function __construct(
        private VariantRegistry $variants,
        private Materializer $materializer,
        private DimensionRegistry $dimensions,
        private VariantsConfig $config,
        private ConnectionInterface $connection,
    ) {}

    /**
     * @param  class-string<Model>  $class
     */
    public function fingerprint(string $class): string
    {
        $layout = $this->variants->layout($class);
        $model = $this->dimensions->model($class);
        $structure = [];

        foreach ($layout->tables as $table) {
            $contexts = [];

            foreach ($this->materializer->contexts($table) as $context) {
                foreach ($table->attributes as $attribute) {
                    $contexts[$context->key()][$attribute] = array_map(
                        static fn (Coordinate $candidate): string => $candidate->key(),
                        $model->candidates($attribute, $context),
                    );
                }
            }

            $structure[$table->name] = [
                'attributes' => $table->attributes,
                'copied' => array_map(static fn (VariantColumn $column): array => (array) $column, $table->copied),
                'indexed' => $table->indexed,
                'required' => $table->required,
                'contexts' => $contexts,
            ];
        }

        return hash('sha256', json_encode($structure, JSON_THROW_ON_ERROR));
    }

    /**
     * @param  class-string<Model>  $class
     * @return self::CURRENT|self::STALE|self::UNRECORDED
     */
    public function state(string $class): string
    {
        $recorded = $this->connection->table($this->config->statesTable)->where('model', $class)->value('fingerprint');

        return match ($recorded) {
            null => self::UNRECORDED,
            $this->fingerprint($class) => self::CURRENT,
            default => self::STALE,
        };
    }

    /**
     * @param  class-string<Model>  $class
     */
    public function record(string $class): void
    {
        $this->connection->table($this->config->statesTable)->upsert(
            [['model' => $class, 'fingerprint' => $this->fingerprint($class), 'built_at' => Date::now()->format('Y-m-d H:i:s')]],
            ['model'],
            ['fingerprint', 'built_at'],
        );
    }
}
