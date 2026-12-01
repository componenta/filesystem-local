<?php

declare(strict_types=1);

namespace Componenta\Filesystem\Local\Exception;

use Componenta\Filesystem\Exception\FilesystemExceptionInterface;

final class MutationBusyException extends \RuntimeException implements FilesystemExceptionInterface {}
