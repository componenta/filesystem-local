<?php

declare(strict_types=1);

namespace Componenta\Filesystem\Local\Exception;

use Componenta\Filesystem\Exception\FilesystemExceptionInterface;

/** The input was consumed during preparation, but destination admission failed. */
final class PreparedWriteBusyException extends \RuntimeException implements FilesystemExceptionInterface
{
    public function __construct(MutationBusyException $previous)
    {
        parent::__construct('Prepared input was consumed, but the destination lock is busy. No file was published by this write.', previous: $previous);
    }
}
