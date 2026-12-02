<?php

declare(strict_types=1);

namespace Componenta\Filesystem\Local\Exception;

use Componenta\Filesystem\Exception\FilesystemExceptionInterface;

final class ReadCleanupException extends \RuntimeException implements FilesystemExceptionInterface
{
    public function __construct(
        \Throwable $closeFailure,
        public readonly ?\Throwable $readFailure = null,
        public readonly ?\Throwable $nativeCloseFailure = null,
    ) {
        parent::__construct('Unable to close owned read stream.', previous: $closeFailure);
    }
}
