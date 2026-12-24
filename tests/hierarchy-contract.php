<?php

declare(strict_types=1);

namespace Componenta\Clock {
    function hrtime(bool $asNumber = false): array|int|float|false
    {
        return $asNumber && isset($GLOBALS['hierarchyScenario']) ? $GLOBALS['hierarchyScenario']['time'] : \hrtime($asNumber);
    }
    function time_nanosleep(int $seconds, int $nanoseconds): array|bool
    {
        $microseconds = $seconds * 1_000_000 + intdiv($nanoseconds, 1_000);
        if (isset($GLOBALS['hierarchyScenario'])) $GLOBALS['hierarchyScenario']['time'] += $microseconds * 1000;
        else return \time_nanosleep($seconds, $nanoseconds);
        return true;
    }
}

namespace Componenta\Filesystem\Local {
    function fopen(string $filename,string $mode)
    {
        if (($GLOBALS['hierarchyPoolFailCreate'] ?? false) && $mode === 'xb' && basename($filename) === 'slot-80') return false;
        return \fopen($filename,$mode);
    }
    function rename(string $from,string $to): bool
    {
        if (($GLOBALS['hierarchyPoolFailPublish'] ?? false) && basename($to) === LocalFileLocks::HIERARCHICAL_NAME) return false;
        return \rename($from,$to);
    }
    function flock($handle,int $operation,&$wouldBlock=null): bool
    {
        if (isset($GLOBALS['hierarchyScenario'])) {
            $scenario = &$GLOBALS['hierarchyScenario'];
            $path = stream_get_meta_data($handle)['uri'];
            $scenario['attempts'][]=[$path,$operation,$scenario['time']];
            if ($scenario['time'] < ($scenario['blockedUntil'][$path] ?? 0)) { $wouldBlock=1;return false; }
        }
        return \flock($handle,$operation,$wouldBlock);
    }
    function fclose($handle): bool
    {
        if (isset($GLOBALS['hierarchyScenario'])) {
            $scenario = &$GLOBALS['hierarchyScenario'];
            $path = stream_get_meta_data($handle)['uri'];
            $scenario['closed'][]=$path;
            $ok=\fclose($handle);
            return $path===$scenario['closeFail']?false:$ok;
        }
        return \fclose($handle);
    }
    function fsync($handle): bool
    {
        if (isset($GLOBALS['hierarchySync'])) {
            $GLOBALS['hierarchySync'][]=stream_get_meta_data($handle)['uri'];
            if(count($GLOBALS['hierarchySync'])===$GLOBALS['hierarchySyncFailAt'])return false;
        }
        return \fsync($handle);
    }
}

namespace {
    use Componenta\Filesystem\Exception\{InvalidPathException, WriteException};
    use Componenta\Filesystem\Local\{FileMutationLockMode, FilePublicationMode, LocalFileLocks, LocalNamespace, StreamWriteMode, WritableLocalFilesystem};
    use Componenta\Filesystem\Local\Exception\{MutationBusyException, MutationCleanupException, PublicationSyncException};
    use Componenta\Filesystem\StoragePath;

    require __DIR__.'/bootstrap.php';
    // Independent prefix enumeration and strongest-mode oracle, including
    // collisions, repeated paths, ancestors of other requests, and Unicode.
    mt_srand(1901);
    for($i=0;$i<400;++$i){
        $paths=[];$requests=[];
        for($j=0,$n=mt_rand(1,5);$j<$n;++$j){
            $segments=[];
            for($k=0,$depth=mt_rand(1,6);$k<$depth;++$k)$segments[]=['a','b','c','0','файл','x.y'][mt_rand(0,5)];
            $path=implode('/',$segments);$paths[]=new StoragePath($path);
            for($k=1;$k<=count($segments);++$k){
                $prefix=implode('/',array_slice($segments,0,$k));
                $stripe='slot-'.substr(hash('sha256',$prefix),0,2);
                $requests[$stripe]=max($requests[$stripe]??0,$k===count($segments)?LOCK_EX:LOCK_SH);
            }
        }
        ksort($requests,SORT_STRING);
        same($requests,LocalFileLocks::hierarchy($paths));
        same($requests,LocalFileLocks::hierarchy(array_reverse($paths)));
    }
    $parent=new StoragePath('a');$parentSlot=LocalFileLocks::stripe($parent);$colliding=null;
    for($i=0;$i<10000;++$i){$candidate=$parent->join('x'.$i);if(LocalFileLocks::stripe($candidate)===$parentSlot){$colliding=$candidate;break;}}
    if($colliding===null)throw new RuntimeException('Cannot find deterministic ancestor collision.');
    same([$parentSlot=>LOCK_EX],LocalFileLocks::hierarchy([$colliding]));
    same([$parentSlot=>LOCK_EX],LocalFileLocks::hierarchy([$parent,$colliding,$parent]));
    $deep=new StoragePath(str_repeat('a/',2047).'a');
    $expectedDeep=[];
    for($i=1;$i<=strlen($deep->value);$i+=2){
        $slot='slot-'.substr(hash('sha256',substr($deep->value,0,$i)),0,2);
        $expectedDeep[$slot]=max($expectedDeep[$slot]??0,$i===strlen($deep->value)?LOCK_EX:LOCK_SH);
    }
    ksort($expectedDeep,SORT_STRING);
    same($expectedDeep,LocalFileLocks::hierarchy([$deep]));same(true,count($expectedDeep)<=256);
    $base=sys_get_temp_dir().'/componenta-hierarchy-contract-'.bin2hex(random_bytes(12));mkdir($base,0700);
    try{
        foreach($factories as $factory){
            $root=$base.'/root';mkdir($root,0700);
            $make=static fn()=>new WritableLocalFilesystem($root,$factory,fileMutationLockMode:FileMutationLockMode::Hierarchical);
            $hierarchyPoolFailCreate=true;try{fails(WriteException::class,$make);same(['.','..'],scandir($root));}finally{unset($hierarchyPoolFailCreate);}
            $hierarchyPoolFailPublish=true;try{fails(WriteException::class,$make);same(['.','..'],scandir($root));}finally{unset($hierarchyPoolFailPublish);}
            $fs=$make();
            $ns=new LocalNamespace($root);$mode=FileMutationLockMode::Hierarchical;
            $requests=[new StoragePath('a/nested/file'),new StoragePath('b/copy')];
            $plan=LocalFileLocks::hierarchy($requests);$native=[];
            foreach($plan as $slot=>$lock)$native[$root.'/'.LocalFileLocks::HIERARCHICAL_NAME.'/'.$slot]=$lock;
            $ordered=array_keys($native);$last=end($ordered);
            $expected=[[$root,LOCK_SH|LOCK_NB,0]];
            foreach($native as $path=>$lock)$expected[]=[$path,$lock|LOCK_NB,0];
            $reverse=array_reverse(array_merge([$root],$ordered));
            $hierarchyScenario=['time'=>0,'blockedUntil'=>[],'attempts'=>[],'closed'=>[],'closeFail'=>null];
            $locks=$ns->lock(5,array_reverse($requests),$mode);LocalNamespace::releaseLocks($locks,true,null);
            same($expected,$hierarchyScenario['attempts']);same($reverse,$hierarchyScenario['closed']);unset($hierarchyScenario);
            // One wait budget, even when root consumes part of it and the last
            // stripe remains contended. Every opened descriptor is released.
            $hierarchyScenario=['time'=>0,'blockedUntil'=>[$root=>3_000_000,$last=>PHP_INT_MAX],'attempts'=>[],'closed'=>[],'closeFail'=>null];
            fails(MutationBusyException::class,static fn()=>$ns->lock(5,$requests,$mode));
            same(5_000_000,$hierarchyScenario['time']);same($reverse,$hierarchyScenario['closed']);
            $times=array_column(array_filter($hierarchyScenario['attempts'],static fn(array $x)=>$x[0]===$last),2);same([3_000_000,4_000_000],$times);unset($hierarchyScenario);
            $hierarchyScenario=['time'=>0,'blockedUntil'=>[$last=>PHP_INT_MAX],'attempts'=>[],'closed'=>[],'closeFail'=>$ordered[0]];
            $error=fails(MutationCleanupException::class,static fn()=>$ns->lock(0,$requests,$mode));
            same(false,$error->committed);same(true,$error->operationFailure instanceof MutationBusyException);same(true,$error->cleanupFailure instanceof WriteException);same($reverse,$hierarchyScenario['closed']);unset($hierarchyScenario);
            $locks=$ns->lock(0,[$colliding],$mode);same(2,count($locks));LocalNamespace::releaseLocks($locks,true,null);
            // Root and unsafe logical path semantics remain explicit.
            $locks=$ns->lock(0,[new StoragePath()],$mode);same(1,count($locks));LocalNamespace::releaseLocks($locks,true,null);
            fails(InvalidPathException::class,static fn()=>$ns->lock(0,[new StoragePath('.componenta-tmp-bad')],$mode));
            // Core writable contract against actual hierarchical storage.
            $core=(new ReflectionClass(StoragePath::class))->getFileName();
            require_once dirname($core,2).'/tests/Contract/WritableFilesystemContract.php';
            \Componenta\Filesystem\Tests\Contract\WritableFilesystemContract::verify(static fn()=>$fs,same(...),fails(...));
            $fs->directory('sync')->create();$file=$fs->file('sync/file');$synced=new WritableLocalFilesystem($root,$factory,publicationMode:FilePublicationMode::Synced,fileMutationLockMode:$mode);
            foreach([1,2,3,4,-1] as $at){
                $file->write('before');$hierarchySync=[];$hierarchySyncFailAt=$at;
                $input=$factory->createStream('after');
                try{
                    if($at>0){$e=fails(PublicationSyncException::class,static fn()=>$synced->file('sync/file')->writeStream($input,streamMode:StreamWriteMode::Prepared));same($at!==1,$e->published);}
                    else $synced->file('sync/file')->writeStream($input,streamMode:StreamWriteMode::Prepared);
                    same($at===1?'before':'after',$file->read());same($at>0?$at:4,count($hierarchySync));
                    $container=dirname($hierarchySync[0]);same($root,dirname($container));same(true,str_starts_with(basename($container),'.componenta-tmp-v1-'));
                    if($at<0||$at>=2)same($container,$hierarchySync[1]);
                    if($at<0||$at>=3)same($root.'/sync',$hierarchySync[2]);
                    if($at<0||$at>=4)same($root,$hierarchySync[3]);
                    same(true,$input->isReadable());same([],iterator_to_array($fs->stagingNames(),false));
                }finally{$input->close();unset($hierarchySync);}
            }
            // Same-parent (root) Prepared uses the three ordinary fsync calls.
            $input=$factory->createStream('root');$hierarchySync=[];$hierarchySyncFailAt=-1;
            try{$synced->file('root-file')->writeStream($input,streamMode:StreamWriteMode::Prepared);same(3,count($hierarchySync));same($root,$hierarchySync[2]);same('root',$fs->file('root-file')->read());}
            finally{$input->close();unset($hierarchySync);}
            removeTree($root);
        }
        printf("PASS hierarchy contracts: %d checks (%d stream factory variants)\n",$checks,count($factories));
    }finally{unset($hierarchyScenario,$hierarchySync,$hierarchyPoolFailCreate,$hierarchyPoolFailPublish);removeTree($base);}
}
