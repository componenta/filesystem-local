<?php

declare(strict_types=1);

namespace Componenta\Filesystem\Local;

/** Coordination protocol for file and (in Hierarchical mode) tree mutations. */
enum FileMutationLockMode
{
    case PerDirectory;
    case Striped;
    case Hierarchical;
}
