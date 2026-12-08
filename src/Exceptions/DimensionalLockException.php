<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Exceptions;

use RuntimeException;
use Throwable;

/**
 * lockDimensionalValuesForUpdate() cannot give its guarantee, so it
 * refused to read and to call the callback.
 *
 * On SQLite, a surrounding transaction that read before another
 * connection committed keeps reading its older snapshot and cannot take
 * the write lock any more (WAL mode), or waits on a reader that waits on
 * it (rollback journal). The surrounding transaction must be rolled back
 * and retried; IMMEDIATE transactions ('transaction_mode' => 'IMMEDIATE')
 * avoid it, because they take the write lock when they begin.
 */
final class DimensionalLockException extends RuntimeException implements ContentDimensionsException
{
    public function __construct(
        public readonly string $model,
        public readonly mixed $key,
        ?Throwable $previous = null,
    ) {
        // Not worded like a database error: Laravel would take it for one
        // and skip rolling back the savepoint.
        parent::__construct(sprintf(
            'Dimensional values of model [%s]%s cannot be locked: the surrounding SQLite transaction reads a snapshot that another connection has changed since, '
            .'so the callback would decide from stale values. Roll back and retry the surrounding transaction, or use IMMEDIATE transactions.',
            $model,
            is_int($key) || is_string($key) ? " with key [{$key}]" : '',
        ), previous: $previous);
    }
}
