<?php

declare(strict_types=1);

namespace Componenta\Filesystem\Local;

/** Atomic replacement by default; native append is explicitly opt-in. */
enum AppendMode
{
    case Atomic;
    case InPlace;
}
