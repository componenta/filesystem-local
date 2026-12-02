<?php

declare(strict_types=1);

use Componenta\Filesystem\Local\WritableLocalFilesystem;
use Componenta\Filesystem\StoragePath;

require dirname(__DIR__).'/tests/bootstrap.php';
$count = filter_var($argv[1] ?? '10000', FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
if ($count === false) throw new InvalidArgumentException('Entry count must be positive.');
$base = sys_get_temp_dir().'/componenta-tree-bench-'.bin2hex(random_bytes(6));
mkdir($base, 0700);
try {
    mkdir($base.'/source', 0700);
    for ($i = 0; $i < $count; ++$i) {
        if (file_put_contents($base.'/source/'.sprintf('%06d', $i), '') !== 0) {
            throw new RuntimeException('Cannot create fixture file.');
        }
    }
    $fs = new WritableLocalFilesystem($base, $factories[0]);
    gc_collect_cycles(); memory_reset_peak_usage();
    $startMemory = memory_get_usage(); $start = hrtime(true);
    $fs->directory('source')->copyTo(new StoragePath('copy'));
    $peak = memory_get_peak_usage() - $startMemory;
    $elapsed = (hrtime(true) - $start) / 1e9;
    $copied = count(scandir($base.'/copy')) - 2;
    if ($copied !== $count) throw new RuntimeException('Incomplete copy.');
    printf("entries=%d extra-peak=%d bytes elapsed=%.3fs copied=%d\n", $count, $peak, $elapsed, $copied);
} finally { removeTree($base); }
