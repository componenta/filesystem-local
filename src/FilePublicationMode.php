<?php

declare(strict_types=1);

namespace Componenta\Filesystem\Local;

/** Controls synchronization of file writes and ordinary namespace mutations. */
enum FilePublicationMode
{
    case Atomic;
    case Synced;
}
