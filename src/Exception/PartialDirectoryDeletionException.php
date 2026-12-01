<?php

declare(strict_types=1);

namespace Componenta\Filesystem\Local\Exception;

use Componenta\Filesystem\Exception\FilesystemExceptionInterface;
use Componenta\Filesystem\StoragePath;

/** Some descendants were removed; the deletion was not completed. */
final class PartialDirectoryDeletionException extends \RuntimeException implements FilesystemExceptionInterface
{
    public function __construct(
        public readonly int $removedEntries,
        public readonly StoragePath $failedPath,
        \Throwable $previous,
    ) {
        parent::__construct('Recursive directory deletion was partially completed.', previous: $previous);
    }
}
