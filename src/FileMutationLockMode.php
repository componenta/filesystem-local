<?php

declare(strict_types=1);

namespace Componenta\Filesystem\Local;

/** Coordination granularity of file mutations below the storage root. */
enum FileMutationLockMode
{
    case PerDirectory;
    case Striped;
}
