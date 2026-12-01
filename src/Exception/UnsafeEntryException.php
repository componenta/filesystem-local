<?php

declare(strict_types=1);

namespace Componenta\Filesystem\Local\Exception;

use Componenta\Filesystem\Exception\FilesystemExceptionInterface;

final class UnsafeEntryException extends \RuntimeException implements FilesystemExceptionInterface {}
