<?php

declare(strict_types=1);

namespace Componenta\Filesystem\Local\Exception;

use Componenta\Filesystem\Exception\FilesystemExceptionInterface;
use Componenta\Filesystem\StoragePath;

/** Earlier files completed; the attempted file can have been published on failure. */
final class PartialFileCreationException extends \RuntimeException implements FilesystemExceptionInterface
{
    public function __construct(
        public readonly int $completedFiles,
        public readonly StoragePath $failedPath,
        public readonly ?bool $failedFilePublished,
        \Throwable $previous,
    ) {
        parent::__construct('File creation batch did not complete.', previous: $previous);
    }
}
