<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Variants;

use BackedEnum;
use ReflectionEnum;

/**
 * The column a copied attribute gets in its variants table, from the
 * model's cast: a logical type of laravel-tipi/db-schema and its
 * arguments. Always nullable: a context may resolve no value.
 *
 * @internal
 */
final readonly class VariantColumn
{
    public const int STRING_LENGTH = 255;

    private function __construct(
        public string $type,
        public ?int $length = null,
        public ?int $precision = null,
        public ?int $scale = null,
    ) {}

    /**
     * The column for a cast, or null when values of the cast can't be
     * copied into a column (arrays, JSON, objects, encrypted and custom
     * casts). Besides Eloquent's casts, "string:500" gives a string column
     * of that length (the default is 255).
     */
    public static function forCast(?string $cast): ?self
    {
        if ($cast === null || $cast === 'string') {
            return new self('string', length: self::STRING_LENGTH);
        }

        if (preg_match('/^string:([1-9]\d{0,4})$/', $cast, $match) === 1) {
            return new self('string', length: (int) $match[1]);
        }

        if (preg_match('/^decimal:(\d+)$/', $cast, $match) === 1) {
            return new self('decimal', precision: 20, scale: (int) $match[1]);
        }

        if (str_starts_with($cast, 'datetime:') || str_starts_with($cast, 'immutable_datetime:')) {
            return new self('dateTime');
        }

        if (str_starts_with($cast, 'date:') || str_starts_with($cast, 'immutable_date:')) {
            return new self('date');
        }

        $simple = match ($cast) {
            'int', 'integer' => new self('bigInteger'),
            'real', 'float', 'double' => new self('double'),
            'bool', 'boolean' => new self('boolean'),
            'date', 'immutable_date' => new self('date'),
            'datetime', 'immutable_datetime', 'custom_datetime', 'timestamp' => new self('dateTime'),
            default => null,
        };

        if ($simple !== null) {
            return $simple;
        }

        if (enum_exists($cast) && is_subclass_of($cast, BackedEnum::class)) {
            return (string) (new ReflectionEnum($cast))->getBackingType() === 'int'
                ? new self('bigInteger')
                : new self('string', length: self::STRING_LENGTH);
        }

        return null;
    }

    /**
     * The #[Column(...)] arguments of the generated schema, as PHP source.
     */
    public function attributeArguments(): string
    {
        $arguments = ['type: '.var_export($this->type, true)];

        foreach (['length' => $this->length, 'precision' => $this->precision, 'scale' => $this->scale] as $name => $value) {
            if ($value !== null) {
                $arguments[] = "{$name}: {$value}";
            }
        }

        return implode(', ', $arguments);
    }

    /**
     * The PHP type of the generated property (nullable).
     */
    public function phpType(): string
    {
        return match ($this->type) {
            'bigInteger' => '?int',
            'double' => '?float',
            'boolean' => '?bool',
            default => '?string',
        };
    }
}
