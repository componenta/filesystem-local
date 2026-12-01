<?php

declare(strict_types=1);

namespace Componenta\Filesystem\Local\Exception;

use Componenta\Filesystem\Exception\FilesystemExceptionInterface;

final class MutationCleanupException extends \RuntimeException implements FilesystemExceptionInterface
{
    public function __construct(public readonly ?bool $committed, public readonly ?\Throwable $operationFailure = null)
    {
        parent::__construct('Unable to clean up local mutation resources.', previous: $operationFailure);
    }
}
