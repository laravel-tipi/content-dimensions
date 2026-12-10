<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Variants;

use Illuminate\Database\ConnectionInterface;
use Tipi\ContentDimensions\Config\VariantsConfig;

/**
 * The integer ids of dimension values (tipi_dimension_values), loaded once
 * per request or job. Served values get their ids when variants are first
 * written (ensureServed()).
 *
 * @internal
 */
final class DimensionIds
{
    /**
     * @var array<string, array<string, int>>|null Dimension => value => id.
     */
    private ?array $ids = null;

    public function __construct(
        private readonly VariantsConfig $config,
        private readonly ConnectionInterface $connection,
    ) {}

    /**
     * The value's id, or null when it has none (it was never served).
     */
    public function id(string $dimension, string $value): ?int
    {
        return $this->load()[$dimension][$value] ?? null;
    }

    /**
     * The value of an id, or null when unknown.
     */
    public function value(string $dimension, int $id): ?string
    {
        $value = array_search($id, $this->load()[$dimension] ?? [], true);

        return $value === false ? null : (string) $value;
    }

    /**
     * Give every served value an id.
     */
    public function ensureServed(): void
    {
        $missing = [];

        foreach ($this->config->served as $dimension => $values) {
            foreach ($values as $value) {
                if ($this->id($dimension, $value) === null) {
                    $missing[] = ['dimension' => $dimension, 'value' => $value];
                }
            }
        }

        if ($missing !== []) {
            $this->connection->table($this->config->dimensionValuesTable)->insertOrIgnore($missing);
            $this->ids = null;
        }
    }

    /**
     * @return array<string, array<string, int>>
     */
    private function load(): array
    {
        if ($this->ids !== null) {
            return $this->ids;
        }

        $ids = [];

        foreach ($this->connection->table($this->config->dimensionValuesTable)->get(['id', 'dimension', 'value']) as $row) {
            $ids[(string) $row->dimension][(string) $row->value] = (int) $row->id;
        }

        return $this->ids = $ids;
    }
}
