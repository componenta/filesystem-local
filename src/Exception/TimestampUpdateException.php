<?php

declare(strict_types=1);

namespace Componenta\Filesystem\Local\Exception;

use Componenta\Filesystem\Exception\FilesystemExceptionInterface;
use Componenta\Filesystem\StoragePath;

/** Native touch succeeded, but verification or synchronization subsequently failed. */
final class TimestampUpdateException extends \RuntimeException implements FilesystemExceptionInterface
{
    public function __construct(
        public readonly StoragePath $path,
        public readonly bool $confirmed,
        \Throwable $previous,
    ) {
        parent::__construct(
            $confirmed
                ? 'Requested timestamps were observed, but synchronization failed.'
                : 'Native timestamp update succeeded, but the requested values could not be confirmed.',
            previous: $previous,
        );
    }
}
