<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Variants;

/**
 * One variants table of a model: the resolved values of the attributes
 * that vary by one dimension set, one row per model and served context.
 *
 *     wine_locale_variants: locale_id, wine_id, name, name_src, long_description_src
 *
 * Every attribute has a pointer column (*_src): the coordinate its value
 * comes from, which reads fetch by exact key. Copied attributes also have
 * their value, for queries.
 *
 * @internal
 */
final readonly class VariantTable
{
    /**
     * The longest coordinate key a pointer column holds.
     */
    public const int POINTER_LENGTH = 255;

    /**
     * @param  non-empty-string  $ownerColumn
     * @param  non-empty-list<string>  $dimensions  The dimension keys, sorted.
     * @param  non-empty-list<string>  $attributes
     * @param  array<string, VariantColumn>  $copied  Attribute => its value column.
     * @param  list<string>  $indexed
     * @param  list<string>  $required
     */
    public function __construct(
        public string $name,
        public ?string $connection,
        public string $ownerColumn,
        public OwnerKey $ownerKey,
        public string $ownerTable,
        public string $ownerKeyName,
        public array $dimensions,
        public array $attributes,
        public array $copied,
        public array $indexed,
        public array $required,
    ) {}

    /**
     * The dimension set's key: "locale", "locale,market".
     */
    public function set(): string
    {
        return implode(',', $this->dimensions);
    }

    public function has(string $attribute): bool
    {
        return in_array($attribute, $this->attributes, true);
    }

    public function isCopied(string $attribute): bool
    {
        return isset($this->copied[$attribute]);
    }

    /**
     * @return non-empty-string
     */
    public static function contextColumn(string $dimension): string
    {
        return "{$dimension}_id";
    }

    /**
     * @return list<non-empty-string>
     */
    public function contextColumns(): array
    {
        return array_map(self::contextColumn(...), $this->dimensions);
    }

    public static function pointerColumn(string $attribute): string
    {
        return "{$attribute}_src";
    }

    /**
     * The primary key: the context, then the owner.
     *
     * @return non-empty-list<non-empty-string>
     */
    public function primaryKey(): array
    {
        return [...$this->contextColumns(), $this->ownerColumn];
    }

    /**
     * The alias queries give the table at a context.
     */
    public function alias(string $context): string
    {
        return 'tipi_variant_'.substr(hash('sha256', "{$this->name}|{$context}"), 0, 12);
    }

    /**
     * Index names that fit every engine (MySQL allows 64 characters).
     */
    public function indexName(string $suffix): string
    {
        $name = "{$this->name}_{$suffix}";

        return strlen($name) <= 64 ? $name : substr($name, 0, 55).'_'.substr(sha1($name), 0, 8);
    }
}
