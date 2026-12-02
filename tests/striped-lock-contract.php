<?php

declare(strict_types=1);

namespace Componenta\Filesystem\Local {
    function rename(string $from, string $to): bool
    {
        if (($GLOBALS['poolFailPublish'] ?? false) && basename($to) === LocalFileLocks::NAME) return false;
        return \rename($from, $to);
    }

    function fopen(string $filename, string $mode)
    {
        if (($GLOBALS['poolFailCreate'] ?? false) && $mode === 'xb' && basename($filename) === 'slot-80') return false;
        return \fopen($filename,$mode);
    }

    function flock($handle,int $operation,&$wouldBlock=null): bool
    {
        if (isset($GLOBALS['stripeScenario'])) {
            $uri=stream_get_meta_data($handle)['uri'];
            $GLOBALS['stripeScenario']['attempts'][]=[$uri,$operation];
            if ($uri===$GLOBALS['stripeScenario']['block']) { $wouldBlock=1;return false; }
        }
        return \flock($handle,$operation,$wouldBlock);
    }

    function fclose($handle): bool
    {
        if(isset($GLOBALS['stripeScenario'])){
            $uri=stream_get_meta_data($handle)['uri'];
            $GLOBALS['stripeScenario']['closed'][]=$uri;
            $fail=$uri===$GLOBALS['stripeScenario']['closeFail'];
            $ok=\fclose($handle);return $fail?false:$ok;
        }
        return \fclose($handle);
    }
}

namespace {
    use Componenta\Filesystem\Exception\WriteException;
    use Componenta\Filesystem\Local\{FileMutationLockMode,LocalFileLocks,WritableLocalFilesystem};
    use Componenta\Filesystem\Local\Exception\{MutationBusyException,MutationCleanupException};
    use Componenta\Filesystem\StoragePath;

    require __DIR__.'/bootstrap.php';
    $base=sys_get_temp_dir().'/componenta-stripe-contract-'.bin2hex(random_bytes(12));mkdir($base,0700);
    try {
        foreach($factories as $factory){
            $root=$base.'/root';mkdir($root,0700);
            $construct=static fn()=>new WritableLocalFilesystem($root,$factory,fileMutationLockMode:FileMutationLockMode::Striped);
            // Pool creation uses exclusive root admission, before making any changes.
            $lock=fopen($root,'rb');same(true,flock($lock,LOCK_SH|LOCK_NB));
            try{fails(MutationBusyException::class,$construct);same(['.','..'],scandir($root));}finally{fclose($lock);}
            $poolFailCreate=true;try{fails(WriteException::class,$construct);same(['.','..'],scandir($root));}finally{unset($poolFailCreate);}
            $poolFailPublish=true;try{fails(WriteException::class,$construct);same(['.','..'],scandir($root));}finally{unset($poolFailPublish);}
            $fs=$construct();$fs->directory('a')->create();$fs->directory('b')->create();
            $source='a/source';$dest='b/destination';
            $fs->file($source)->write('data');
            $stripes=[LocalFileLocks::stripe(new StoragePath($source)),LocalFileLocks::stripe(new StoragePath($dest))];
            if($stripes[0]===$stripes[1])throw new RuntimeException('Unexpected fixture collision.');
            sort($stripes,SORT_STRING);$slots=array_map(static fn(string $slot):string=>$root.'/'.LocalFileLocks::NAME.'/'.$slot,$stripes);
            clearstatcache(true);$dirs=[$root.'/a',$root.'/b'];usort($dirs,static fn(string $a,string $b):int=>stat($a)['ino']<=>stat($b)['ino']);
            $expected=[[$root,LOCK_SH|LOCK_NB],[$dirs[0],LOCK_SH|LOCK_NB],[$dirs[1],LOCK_SH|LOCK_NB],[$slots[0],LOCK_EX|LOCK_NB],[$slots[1],LOCK_EX|LOCK_NB]];
            $reverse=[$slots[1],$slots[0],$dirs[1],$dirs[0],$root];
            $stripeScenario=['attempts'=>[],'closed'=>[],'block'=>$slots[1],'closeFail'=>null];
            fails(MutationBusyException::class,static fn()=>$fs->file($source)->copyTo(new StoragePath($dest)));
            same($expected,$stripeScenario['attempts']);same($reverse,$stripeScenario['closed']);unset($stripeScenario);
            same(false,$fs->file($dest)->exists());same('data',$fs->file($source)->read());
            $stripeScenario=['attempts'=>[],'closed'=>[],'block'=>$slots[1],'closeFail'=>$slots[0]];
            $error=fails(MutationCleanupException::class,static fn()=>$fs->file($source)->moveTo(new StoragePath($dest)));
            same(false,$error->committed);same(true,$error->operationFailure instanceof MutationBusyException);same(true,$error->cleanupFailure instanceof WriteException);same($reverse,$stripeScenario['closed']);unset($stripeScenario);
            $stripeScenario=['attempts'=>[],'closed'=>[],'block'=>null,'closeFail'=>null];
            $fs->file($source)->moveTo(new StoragePath($dest));same($expected,$stripeScenario['attempts']);same($reverse,$stripeScenario['closed']);unset($stripeScenario);
            $stripeScenario=['attempts'=>[],'closed'=>[],'block'=>null,'closeFail'=>null];
            $fs->file($dest)->moveTo(new StoragePath($source));same($expected,$stripeScenario['attempts']);same($reverse,$stripeScenario['closed']);unset($stripeScenario);
            same('data',$fs->file($source)->read());same(false,$fs->file($dest)->exists());
            // Subsequent root-exclusive operations prove all locks have been released.
            $fs->directory('b')->delete();same(false,$fs->directory('b')->exists());
            removeTree($root);
        }
        printf("PASS striped lock contract: %d checks (%d stream factory variants)\n",$checks,count($factories));
    }finally{unset($stripeScenario);removeTree($base);}
}
