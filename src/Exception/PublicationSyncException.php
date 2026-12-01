<?php

declare(strict_types=1);

namespace Componenta\Filesystem\Local\Exception;

use Componenta\Filesystem\Exception\FilesystemExceptionInterface;

/** A requested synchronization failed; visibility and durability are distinct. */
final class PublicationSyncException extends \RuntimeException implements FilesystemExceptionInterface
{
    public function __construct(public readonly bool $published, ?\Throwable $previous = null)
    {
        parent::__construct(
            $published ? 'File was published, but synchronization failed.' : 'Synchronization failed before file publication.',
            previous: $previous,
        );
    }
}
