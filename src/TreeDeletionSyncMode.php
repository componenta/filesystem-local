<?php

declare(strict_types=1);

namespace Componenta\Filesystem\Local;

/** Synchronization policy for recursive deletion in Synced publication mode. */
enum TreeDeletionSyncMode
{
    case PerEntry;
    case PerParent;
}
