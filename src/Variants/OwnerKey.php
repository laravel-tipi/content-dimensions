<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Variants;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * The type of a variants table's owner column: the model's key type.
 *
 * @internal
 */
enum OwnerKey: string
{
    case Int = 'int';
    case Uuid = 'uuid';
    case Ulid = 'ulid';
    case String = 'string';

    public const int STRING_LENGTH = 64;

    public static function of(Model $model): self
    {
        if (in_array($model->getKeyType(), ['int', 'integer'], true)) {
            return self::Int;
        }

        $traits = class_uses_recursive($model);

        return match (true) {
            isset($traits[HasUuids::class]) => self::Uuid,
            isset($traits[HasUlids::class]) => self::Ulid,
            default => self::String,
        };
    }

    /**
     * The owner property of the generated schema, as PHP source.
     */
    public function property(string $column): string
    {
        return match ($this) {
            self::Int => "#[ForeignId]\n    public int \${$column};",
            self::Uuid => "#[Column(type: 'uuid')]\n    public string \${$column};",
            self::Ulid => "#[Column(type: 'ulid')]\n    public string \${$column};",
            self::String => '#[Column(length: '.self::STRING_LENGTH.")]\n    public string \${$column};",
        };
    }
}
