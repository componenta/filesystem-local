<?php

declare(strict_types=1);

namespace Componenta\Filesystem\Local;

/** Controls synchronization of staged file content and publication directory entries. */
enum FilePublicationMode
{
    case Atomic;
    case Synced;
}
