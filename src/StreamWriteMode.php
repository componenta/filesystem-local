<?php

declare(strict_types=1);

namespace Componenta\Filesystem\Local;

/** Controls when the destination-specific mutation locks are acquired. */
enum StreamWriteMode
{
    case Locked;
    case Prepared;
}
