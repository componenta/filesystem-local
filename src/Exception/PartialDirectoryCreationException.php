<?php

declare(strict_types=1);

namespace Componenta\Filesystem\Local\Exception;

use Componenta\Filesystem\Exception\FilesystemExceptionInterface;
use Componenta\Filesystem\StoragePath;

/** Some directories were created; the requested directory creation did not complete. */
final class PartialDirectoryCreationException extends \RuntimeException implements FilesystemExceptionInterface
{
    public function __construct(
        public readonly int $createdEntries,
        public readonly StoragePath $failedPath,
        \Throwable $previous,
    ) {
        parent::__construct('Recursive directory creation was partially completed.', previous: $previous);
    }
}
