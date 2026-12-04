<?php

declare(strict_types=1);

namespace Componenta\Filesystem\Local {
    function pausePoolProvisioning():void
    {
        echo "ready\n";fflush(STDOUT);
        if(fgets(STDIN)!=="go\n")throw new \RuntimeException('Unexpected provisioning command.');
    }

    function fopen(string $filename,string $mode,bool $use_include_path=false,$context=null)
    {
        if(($GLOBALS['poolPhase']??null)==='partial'&&$mode==='xb'
            &&basename($filename)==='slot-08'&&basename(dirname($filename))===LocalStaging::PAYLOAD){
            pausePoolProvisioning();
        }
        return $context===null?\fopen($filename,$mode,$use_include_path):\fopen($filename,$mode,$use_include_path,$context);
    }

    function rename(string $from,string $to):bool
    {
        $pool=in_array(basename($to),[LocalFileLocks::NAME,LocalFileLocks::HIERARCHICAL_NAME],true);
        if($pool&&$GLOBALS['poolPhase']==='before')pausePoolProvisioning();
        $ok=\rename($from,$to);
        if($pool&&$ok&&$GLOBALS['poolPhase']==='after')pausePoolProvisioning();
        return $ok;
    }
}

namespace {
    use Componenta\Filesystem\Local\{FileMutationLockMode,WritableLocalFilesystem};

    require __DIR__.'/bootstrap.php';
    $poolPhase=$argv[3];
    $mode=constant(FileMutationLockMode::class.'::'.$argv[2]);
    new WritableLocalFilesystem($argv[1],$factories[0],fileMutationLockMode:$mode);
    throw new RuntimeException('Worker unexpectedly completed provisioning.');
}
