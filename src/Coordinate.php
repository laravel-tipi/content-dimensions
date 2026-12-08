<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions;

use Stringable;
use Tipi\ContentDimensions\Exceptions\InvalidCoordinateException;

/**
 * An immutable point in dimension space: a value for each of some
 * dimensions, such as market "germany" and locale "de".
 *
 * Its key ("locale:de|market:germany") identifies stored values. Dimensions
 * are sorted by key, never by configuration, so reordering the fallback
 * configuration cannot change what is stored where. Keys and values are
 * restricted to characters that need no escaping, so every key parses back
 * into exactly one coordinate.
 */
final readonly class Coordinate implements Stringable
{
    public const string KEY_PATTERN = '/^[a-z][a-z0-9_]*$/';

    public const string VALUE_PATTERN = '/^[A-Za-z0-9._-]+$/';

    /**
     * @param  array<string, string>  $values  Sorted by dimension key.
     */
    private function __construct(
        private array $values,
    ) {}

    /**
     * @param  array<array-key, mixed>  $values  Dimension key => value.
     *
     * @throws InvalidCoordinateException
     */
    public static function of(array $values): self
    {
        $validated = [];

        foreach ($values as $dimension => $value) {
            if (! is_string($dimension) || ! self::isValidKey($dimension)) {
                throw InvalidCoordinateException::invalidDimension($dimension);
            }

            if (! is_string($value) || ! self::isValidValue($value)) {
                throw InvalidCoordinateException::invalidValue($dimension, $value);
            }

            $validated[$dimension] = $value;
        }

        ksort($validated, SORT_STRING);

        return new self($validated);
    }

    public static function empty(): self
    {
        return new self([]);
    }

    /**
     * Parse a key produced by key(). Only the canonical form is accepted,
     * so each coordinate has exactly one key.
     *
     * @throws InvalidCoordinateException
     */
    public static function fromKey(string $key): self
    {
        if ($key === '') {
            return self::empty();
        }

        $values = [];

        foreach (explode('|', $key) as $pair) {
            $parts = explode(':', $pair);

            if (count($parts) !== 2) {
                throw InvalidCoordinateException::malformedKey($key, "[{$pair}] is not a dimension:value pair");
            }

            [$dimension, $value] = $parts;

            if (array_key_exists($dimension, $values)) {
                throw InvalidCoordinateException::malformedKey($key, "dimension [{$dimension}] appears twice");
            }

            $values[$dimension] = $value;
        }

        $coordinate = self::of($values);

        if ($coordinate->key() !== $key) {
            throw InvalidCoordinateException::malformedKey($key, 'dimensions must be sorted by key');
        }

        return $coordinate;
    }

    public static function isValidKey(string $dimension): bool
    {
        return preg_match(self::KEY_PATTERN, $dimension) === 1;
    }

    public static function isValidValue(string $value): bool
    {
        return preg_match(self::VALUE_PATTERN, $value) === 1;
    }

    /**
     * The stable string form, e.g. "locale:de|market:germany"; "" when empty.
     */
    public function key(): string
    {
        $pairs = [];

        foreach ($this->values as $dimension => $value) {
            $pairs[] = "{$dimension}:{$value}";
        }

        return implode('|', $pairs);
    }

    /**
     * @return array<string, string> Dimension key => value, sorted by dimension key.
     */
    public function values(): array
    {
        return $this->values;
    }

    /**
     * @return list<string> Sorted.
     */
    public function dimensions(): array
    {
        return array_keys($this->values);
    }

    public function has(string $dimension): bool
    {
        return array_key_exists($dimension, $this->values);
    }

    /**
     * @throws InvalidCoordinateException
     */
    public function get(string $dimension): string
    {
        return $this->values[$dimension] ?? throw InvalidCoordinateException::missingDimension($this->key(), $dimension);
    }

    /**
     * @throws InvalidCoordinateException
     */
    public function with(string $dimension, string $value): self
    {
        return self::of([...$this->values, $dimension => $value]);
    }

    public function without(string $dimension): self
    {
        $values = $this->values;
        unset($values[$dimension]);

        return new self($values);
    }

    /**
     * The values of the given dimensions that this coordinate has.
     *
     * @param  list<string>  $dimensions
     */
    public function only(array $dimensions): self
    {
        return new self(array_intersect_key($this->values, array_flip($dimensions)));
    }

    public function isEmpty(): bool
    {
        return $this->values === [];
    }

    public function equals(self $other): bool
    {
        return $this->values === $other->values;
    }

    public function __toString(): string
    {
        return $this->key();
    }
}
