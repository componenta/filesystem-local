<?php

declare(strict_types=1);

namespace Componenta\Filesystem\Local\Exception;

use Componenta\Filesystem\Exception\FilesystemExceptionInterface;
use Componenta\Filesystem\StoragePath;

/** A namespace mutation changed visible state, but synchronization could not be confirmed. */
final class NamespaceSyncException extends \RuntimeException implements FilesystemExceptionInterface
{
    public function __construct(
        public readonly StoragePath $directory,
        public readonly int $changedEntries,
        public readonly bool $completed,
        \Throwable $previous,
        public readonly ?\Throwable $operationFailure = null,
    ) {
        parent::__construct(
            $completed
                ? 'Namespace mutation completed, but synchronization could not be confirmed.'
                : 'Namespace mutation was partially applied; synchronization could not be confirmed.',
            previous: $previous,
        );
    }
}
