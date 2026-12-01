<?php

declare(strict_types=1);

namespace Componenta\Filesystem\Local\Exception;

use Componenta\Filesystem\Exception\FilesystemExceptionInterface;

/** The append was attempted; a prefix or all requested bytes may be visible. */
final class InPlaceAppendException extends \RuntimeException implements FilesystemExceptionInterface
{
    public function __construct(
        public readonly int $originalSize,
        public readonly int $requestedBytes,
        \Throwable $previous,
    ) {
        parent::__construct('In-place append failed; file content may have changed.', previous: $previous);
    }
}
