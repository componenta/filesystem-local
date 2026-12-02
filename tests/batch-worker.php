<?php

declare(strict_types=1);

namespace Componenta\Filesystem\Local {
    function rename(string $from,string $to): bool
    {
        if ($to === $GLOBALS['batchPauseTarget']) {
            echo "ready\n";fflush(STDOUT);
            if (fgets(STDIN)!=="go\n") throw new \RuntimeException('Unexpected batch worker signal.');
        }
        return \rename($from,$to);
    }
}
namespace {
    use Componenta\Filesystem\Local\{FileMutationLockMode,WritableLocalFilesystem};
    require __DIR__.'/bootstrap.php';
    $mode=constant(FileMutationLockMode::class.'::'.$argv[2]);
    $batchPauseTarget=$argv[1].'/work/one';
    $fs=new WritableLocalFilesystem($argv[1],$factories[0],fileMutationLockMode:$mode);
    $fs->directory('work')->createFiles([['one','1'],['two','2']]);
    echo "written\n";fflush(STDOUT);
}
