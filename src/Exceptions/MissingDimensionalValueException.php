<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Exceptions;

use RuntimeException;

class MissingDimensionalValueException extends RuntimeException implements ContentDimensionsException
{
    /**
     * @param  bool|list<string>  $fallback  The dimensions that fell back: all (true), none (false) or these.
     */
    public function __construct(
        public readonly string $model,
        public readonly mixed $key,
        public readonly string $attribute,
        public readonly string $coordinate,
        public readonly bool|array $fallback,
    ) {
        parent::__construct(sprintf(
            'Model [%s]%s has no value for [%s] at [%s]%s.',
            $model,
            is_int($key) || is_string($key) ? " with key [{$key}]" : '',
            $attribute,
            $coordinate,
            match (true) {
                $fallback === true => ' or any of its fallbacks',
                is_array($fallback) && $fallback !== [] => ' or any of its fallbacks across ['.implode(', ', $fallback).']',
                default => '',
            },
        ));
    }
}
