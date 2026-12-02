<?php

declare(strict_types=1);

namespace Componenta\Filesystem\Local\Exception;

use Componenta\Filesystem\Exception\ReadCleanupException as BaseReadCleanupException;

final class ReadCleanupException extends BaseReadCleanupException
{
    public function __construct(
        \Throwable $closeFailure,
        ?\Throwable $readFailure = null,
        public readonly ?\Throwable $nativeCloseFailure = null,
    ) {
        parent::__construct($closeFailure, $readFailure);
    }
}
