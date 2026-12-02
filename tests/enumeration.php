<?php

declare(strict_types=1);

namespace Componenta\Filesystem\Local {
    function opendir(string $directory) {
        $handle=\opendir($directory);
        if (is_resource($handle)&&($GLOBALS['enumerationProbePath']??null)===$directory) {
            $GLOBALS['enumerationProbeHandles'][]=$handle;
        }
        return $handle;
    }
    function readdir($handle): string|false {
        foreach ($GLOBALS['enumerationProbeHandles']??[] as $probe) {
            if ($handle!==$probe) continue;
            if (++$GLOBALS['enumerationProbeReads']===$GLOBALS['enumerationFailAt']) {
                // A genuine PHP E_WARNING, not E_USER_WARNING.
                \fopen($GLOBALS['enumerationNeverExists'],'rb');
            }
            break;
        }
        return \readdir($handle);
    }
    function lstat(string $filename): array|false {
        if (($GLOBALS['enumerationStatFailure']??null)===$filename) return false;
        return \lstat($filename);
    }
}

namespace {
    use Componenta\Filesystem\Exception\ReadException;
    use Componenta\Filesystem\Local\{LocalFilesystem, LocalNamespace, LocalFileLocks, LocalStaging, WritableLocalFilesystem};
    use Componenta\Filesystem\Local\Exception\UnsafeEntryException;

    require __DIR__.'/bootstrap.php';
    $root=sys_get_temp_dir().'/componenta-enumeration-'.bin2hex(random_bytes(12));
    mkdir($root,0700);
    $enumerationNeverExists=$root.'/never-exists';
    $enumerationProbePath=null;$enumerationProbeHandles=[];$enumerationProbeReads=0;$enumerationFailAt=0;$enumerationStatFailure=null;

    function currentHandler(): mixed {
        $previous=set_error_handler(static fn():bool=>false);
        restore_error_handler();
        return $previous;
    }
    function observeEnumeration(string $path,int $failAt,callable $operation,?string $exception=null): mixed {
        $GLOBALS['enumerationProbePath']=$path;
        $GLOBALS['enumerationProbeHandles']=[];
        $GLOBALS['enumerationProbeReads']=0;
        $GLOBALS['enumerationFailAt']=$failAt;
        $handler=currentHandler();
        try {
            $result=$exception===null?$operation():fails($exception,$operation);
            same(true,count($GLOBALS['enumerationProbeHandles'])>0,'Expected native enumeration');
            same($handler,currentHandler(),'Application error handler must be restored');
            foreach($GLOBALS['enumerationProbeHandles'] as $handle) same(false,is_resource($handle),'Native listing must close on every exit');
            if ($failAt>0) same($failAt,$GLOBALS['enumerationProbeReads'],'Selected read fault was exercised');
            return $result;
        } finally {
            $GLOBALS['enumerationProbePath']=null;
            $GLOBALS['enumerationProbeHandles']=[];
            $GLOBALS['enumerationFailAt']=0;
        }
    }

    try {
        mkdir($root.'/work',0700);
        file_put_contents($root.'/work/existing','data');
        $ns=new LocalNamespace($root);
        // Existing and absent native names use the same verified scan primitive.
        same(true,observeEnumeration($root.'/work',0,static fn()=>$ns->containsNativeName($root.'/work','existing')));
        same(false,observeEnumeration($root.'/work',0,static fn()=>$ns->containsNativeName($root.'/work','missing')));
        foreach ($factories as $factory) {
            $read=new LocalFilesystem($root,$factory);
            $write=new WritableLocalFilesystem($root,$factory);
            // A warning during a negative scan must not become "absent".
            observeEnumeration($root.'/work',2,static fn()=>$read->file('work/missing')->exists(),ReadException::class);
            // A warning during lazy directory enumeration must not become EOF.
            observeEnumeration($root.'/work',2,static fn()=>paths($read->directory('work')),ReadException::class);
            // Lock-pool inspection retains its fail-closed behavior.
            $device=\lstat($root)['dev'];
            observeEnumeration($root,2,static fn()=>LocalFileLocks::inspect($ns,$root,$device,true),ReadException::class);
            // Recovery may report false only after a successful absence scan.
            $name=LocalStaging::PREFIX.str_repeat('a',32);
            same(false,observeEnumeration($root.'/work',0,static fn()=>$write->recoverStaging('work',$name)));
            observeEnumeration($root.'/work',2,static fn()=>$write->recoverStaging('work',$name),ReadException::class);
            LocalStaging::create($root.'/work/'.$name);
            $enumerationStatFailure=$root.'/work/'.$name;
            try {
                observeEnumeration($root.'/work',0,static fn()=>$write->recoverStaging('work',$name),ReadException::class);
                same(true,is_dir($enumerationStatFailure));
            } finally { $enumerationStatFailure=null; }
            same(true,$write->recoverStaging('work',$name));
            same('data',$read->file('work/existing')->read());
        }
        printf("PASS fail-closed native enumeration: %d checks\n",$checks);
    } finally {removeTree($root);}
}
