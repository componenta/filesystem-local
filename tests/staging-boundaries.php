<?php

declare(strict_types=1);

namespace Componenta\Filesystem\Local {
    function fwrite($handle,string $bytes,?int $length=null): int|false
    {
        if(basename(stream_get_meta_data($handle)['uri'])==='protocol'&&($GLOBALS['boundaryFault']??null)==='short-marker'){
            ++$GLOBALS['boundaryFaultCalls'];
            return \fwrite($handle,substr($bytes,0,-1));
        }
        return $length===null?\fwrite($handle,$bytes):\fwrite($handle,$bytes,$length);
    }

    function fflush($handle): bool
    {
        if(basename(stream_get_meta_data($handle)['uri'])==='protocol'&&($GLOBALS['boundaryFault']??null)==='marker-flush'){
            ++$GLOBALS['boundaryFaultCalls'];
            return false;
        }
        return \fflush($handle);
    }

    function stream_copy_to_stream($from,$to,?int $length=null,int $offset=0): int|false
    {
        $copied=$length===null?\stream_copy_to_stream($from,$to):\stream_copy_to_stream($from,$to,$length,$offset);
        if(($GLOBALS['boundaryFault']??null)==='copy-count'&&$copied!==false){
            ++$GLOBALS['boundaryFaultCalls'];
            return $copied-1;
        }
        return $copied;
    }

    function feof($handle): bool
    {
        if(($GLOBALS['boundaryFault']??null)==='copy-eof'&&stream_get_meta_data($handle)['uri']===$GLOBALS['boundarySource']){
            ++$GLOBALS['boundaryFaultCalls'];
            return false;
        }
        return \feof($handle);
    }

    function mkdir(string $path,int $permissions=0777,bool $recursive=false,$context=null): bool
    {
        // Count staging creation, independent of successful final publication.
        if(LocalStaging::isName(basename($path))){
            ++$GLOBALS['boundaryContainers'];
            if($GLOBALS['boundaryStopAtStaging']??false)throw new \RuntimeException('Staging preflight accepted.');
        }
        return $context===null?\mkdir($path,$permissions,$recursive):\mkdir($path,$permissions,$recursive,$context);
    }
}

namespace {
    use Componenta\Filesystem\{StoragePath};
    use Componenta\Filesystem\Exception\{InvalidOperationException,InvalidPathException,WriteException};
    use Componenta\Filesystem\Local\{LocalFilesystem,LocalNamespace,LocalFileLocks,LocalStagedFile,LocalStaging,FilePublicationMode,FileMutationLockMode,WritableLocalFilesystem};
    use Componenta\Filesystem\Local\Exception\UnsafeEntryException;

    require __DIR__.'/bootstrap.php';
    $base=sys_get_temp_dir().'/componenta-staging-boundaries-'.bin2hex(random_bytes(12));
    mkdir($base,0700);
    $boundaryFault=null;$boundaryFaultCalls=0;$boundaryContainers=0;

    /** Return valid path segments whose joined suffix, including slashes, has exactly $bytes bytes. */
    function boundarySegments(int $bytes): array
    {
        $parts=[];
        while($bytes>0){
            $width=min(201,$bytes);
            if($bytes-$width===1)--$width;
            if($width<2)throw new LogicException('Invalid fixture suffix length.');
            $parts[]=str_repeat('x',$width-1);
            $bytes-=$width;
        }
        return $parts;
    }

    function boundaryDirectory(string $parent,array $segments): string
    {
        foreach($segments as $segment){
            $parent.='/'.$segment;
            if(!is_dir($parent)&&!mkdir($parent,0700))throw new RuntimeException('Cannot create native boundary fixture.');
        }
        return $parent;
    }

    try{
        foreach($factories as $factory){
            $root=$base.'/root';mkdir($root,0700);
            $fs=new WritableLocalFilesystem($root,$factory);
            $ns=new LocalNamespace($root);

            // One staging attempt has a single preparation/publication lifecycle.
            $target=$root.'/target';
            $stage=new LocalStagedFile($target,FilePublicationMode::Atomic);
            try{
                fails(LogicException::class,static fn()=>$stage->publish());
                same(false,is_file($target));
                $stage->prepare(['first']);
                fails(LogicException::class,static fn()=>$stage->prepare(['second']));
                $stage->publish();
                same('first',file_get_contents($target));
                fails(LogicException::class,static fn()=>$stage->publish());
                $stage->finish(null);same('first',file_get_contents($target));
            }finally{$stage->finish(null);}
            $stage=new LocalStagedFile($target,FilePublicationMode::Atomic);
            $stage->finish(null);
            fails(LogicException::class,static fn()=>$stage->prepare(['must not create']));
            fails(LogicException::class,static fn()=>$stage->publish());
            same('first',file_get_contents($target));
            same([],iterator_to_array($fs->stagingNames(),false));

            // Independently fail the protocol marker's write and flush.
            // Neither failure may publish a pool or leave a reusable partial one.
            foreach(['short-marker','marker-flush'] as $fault){
                $boundaryFault=$fault;$boundaryFaultCalls=0;
                try{
                    fails(WriteException::class,static fn()=>new WritableLocalFilesystem($root,$factory,fileMutationLockMode:FileMutationLockMode::Striped));
                }finally{$boundaryFault=null;}
                same(1,$boundaryFaultCalls,$fault);
                same(false,is_dir($root.'/'.LocalFileLocks::NAME));
                same([],iterator_to_array($fs->stagingNames(),false));
                same('first',file_get_contents($target));
            }
            $striped=new WritableLocalFilesystem($root,$factory,fileMutationLockMode:FileMutationLockMode::Striped);
            same(259,count(scandir($root.'/'.LocalFileLocks::NAME)));
            same([],iterator_to_array($striped->stagingNames(),false));

            // Exact Linux pathname boundary for the longest pool entry.
            // The marker is longer than each slot and the owner marker.
            $extra=1+strlen(LocalStaging::PREFIX)+32+1+strlen(LocalStaging::PAYLOAD)+strlen('/protocol');
            $longRootLength=4095-$extra;
            $longBase=$root.'/pool-boundary';mkdir($longBase,0700);
            $longRoot=boundaryDirectory($longBase,boundarySegments($longRootLength-strlen($longBase)));
            same($longRootLength,strlen($longRoot));
            // This is a preflight boundary, not a guarantee of PHP wrapper
            // support. In particular fopen can refuse the 4095-byte marker.
            // Stop at the first mkdir after the boundary has been accepted.
            $before=$boundaryContainers;$boundaryStopAtStaging=true;
            try{
                $error=fails(RuntimeException::class,static fn()=>new WritableLocalFilesystem($longRoot,$factory,fileMutationLockMode:FileMutationLockMode::Striped));
                same('Staging preflight accepted.',$error->getMessage());
            }finally{unset($boundaryStopAtStaging);}
            same($before+1,$boundaryContainers);
            same(['.','..'],scandir($longRoot));
            // An ordinary pool must also succeed on a real, shorter root.
            $shortRoot=$root.'/pool-short';mkdir($shortRoot,0700);
            $shortFs=new WritableLocalFilesystem($shortRoot,$factory,fileMutationLockMode:FileMutationLockMode::Striped);
            same(true,is_file($shortRoot.'/'.LocalFileLocks::NAME.'/protocol'));
            same(259,count(scandir($shortRoot.'/'.LocalFileLocks::NAME)));
            same([],iterator_to_array($shortFs->stagingNames(),false));
            $tooLongBase=$root.'/pool-too-long';mkdir($tooLongBase,0700);
            $tooLong=boundaryDirectory($tooLongBase,boundarySegments($longRootLength+1-strlen($tooLongBase)));
            $before=$boundaryContainers;
            fails(InvalidPathException::class,static fn()=>new WritableLocalFilesystem($tooLong,$factory,fileMutationLockMode:FileMutationLockMode::Striped));
            same($before,$boundaryContainers,'An over-limit pool must fail before staging creation.');
            same(['.','..'],scandir($tooLong));
            removeTree($longBase);removeTree($tooLongBase);

            // Directory root is an invalid transfer destination independently
            // of source existence; don't proceed into source preflight.
            foreach(['copyTo','moveTo'] as $method){
                fails(InvalidOperationException::class,static fn()=>$fs->directory('absent')->{$method}(new StoragePath()));
            }

            // Copy completeness: a returned count that disagrees with the
            // observed source size is an error even if EOF is reached.
            // Likewise a successful byte count is insufficient without EOF.
            $source=$fs->directory('source');$source->create();
            $source->file('f')->write('payload');
            $boundarySource=$root.'/source/f';
            foreach(['copy-count','copy-eof'] as $fault){
                $boundaryFault=$fault;$boundaryFaultCalls=0;
                try{
                    fails(WriteException::class,static fn()=>$source->copyTo(new StoragePath('copy')));
                }finally{$boundaryFault=null;}
                same(1,$boundaryFaultCalls,$fault);
                same(false,$fs->directory('copy')->exists());
                same([],iterator_to_array($fs->stagingNames(),false));
                same('payload',$source->file('f')->read());
            }
            $source->copyTo(new StoragePath('copy'))->deleteRecursively();
            $source->deleteRecursively();

            // Build a real tree whose longest staged payload filename is
            // exactly PATH_MAX-1. The final logical tree is shorter.
            $sourceNative=$root.'/long-source';mkdir($sourceNative,0700);
            $stageLength=strlen($root)+1+strlen(LocalStaging::PREFIX)+32+1+strlen(LocalStaging::PAYLOAD);
            $segments=boundarySegments(4095-$stageLength);
            $leaf=array_pop($segments);
            $parent=boundaryDirectory($sourceNative,$segments);
            file_put_contents($parent.'/'.$leaf,'edge');
            $suffix=implode('/',array_merge($segments,[$leaf]));
            same(4095,$stageLength+1+strlen($suffix));
            $longSource=$fs->directory('long-source');
            $before=$boundaryContainers;$boundaryStopAtStaging=true;
            try{
                $error=fails(RuntimeException::class,static fn()=>$longSource->copyTo(new StoragePath('long-copy')));
                same('Staging preflight accepted.',$error->getMessage());
            }finally{unset($boundaryStopAtStaging);}
            same($before+1,$boundaryContainers);
            same(false,$fs->directory('long-copy')->exists());
            same('edge',$fs->file('long-source/'.$suffix)->read());
            // The extra byte is legal at both source and final target, but
            // exceeds the private staging path. Reject before creating it.
            rename($parent.'/'.$leaf,$parent.'/'.$leaf.'z');
            $before=$boundaryContainers;
            fails(InvalidPathException::class,static fn()=>$longSource->copyTo(new StoragePath('long-copy')));
            same($before,$boundaryContainers);
            same(false,$fs->directory('long-copy')->exists());
            same('edge',$fs->file('long-source/'.$suffix.'z')->read());
            same([],iterator_to_array($fs->stagingNames(),false));
            $longSource->deleteRecursively();
            removeTree($root);
        }
        printf("PASS staging and copy boundary contracts: %d checks (%d stream factory variants)\n",$checks,count($factories));
    }finally{$boundaryFault=null;removeTree($base);}
}
