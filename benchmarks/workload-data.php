<?php

declare(strict_types=1);

/** Fixed binary-safe payload of exactly 256 KiB for each worker and operation. */
function workloadPayload(int $worker,int $round):string
{
    $header=pack('N2',$worker,$round);
    return $header.str_repeat("\xA5",262144-strlen($header));
}
