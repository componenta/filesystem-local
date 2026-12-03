<?php

declare(strict_types=1);

namespace Componenta\Stdlib {
    // Test the production ResourceStreamWriter against real streams and injected short writes.
    function fwrite($handle, string $content): int|false
    {
        if (isset($GLOBALS['appendWriteBytes'])) {
            $GLOBALS['appendWriteBytes'] += strlen($content);
            ++$GLOBALS['appendWriteCalls'];
            if ($GLOBALS['appendShortWrite']) {
                if ($GLOBALS['appendWriteCalls'] === 1) return \fwrite($handle, substr($content,0,2));
                return false;
            }
        }
        return \fwrite($handle, $content);
    }
}

namespace Componenta\Filesystem\Local {
    function fflush($handle): bool
    {
        $ok = \fflush($handle);
        return ($GLOBALS['appendFlushFail'] ?? false) && str_starts_with(stream_get_meta_data($handle)['mode'],'a') ? false : $ok;
    }

    function fsync($handle): bool
    {
        $GLOBALS['appendSyncEvents'][] = (fstat($handle)['mode'] & 0170000) === 0040000 ? 'dir' : 'file';
        return ($GLOBALS['appendSyncFail'] ?? false) ? false : \fsync($handle);
    }

    function fclose($handle): bool
    {
        $fail = ($GLOBALS['appendCloseFail'] ?? false) && str_starts_with(stream_get_meta_data($handle)['mode'],'a');
        $ok = \fclose($handle);
        return $fail ? false : $ok;
    }
}

namespace {
    use Componenta\Filesystem\Exception\{EntryNotFoundException, EntryTypeMismatchException, WriteException};
    use Componenta\Filesystem\Local\{AppendMode, FilePublicationMode, WritableLocalFilesystem};
    use Componenta\Filesystem\Local\Exception\{InPlaceAppendException, MutationBusyException, MutationCleanupException, PublicationSyncException, UnsafeEntryException};

    require __DIR__.'/bootstrap.php';
    $base = sys_get_temp_dir().'/componenta-append-'.bin2hex(random_bytes(12)); mkdir($base,0700);
    try {
        foreach ($factories as $factory) {
            $fs=new WritableLocalFilesystem($base,$factory);
            $f=$fs->file('f');
            try {
                $f->append('',AppendMode::InPlace);
            } catch (Throwable $failure) {
                throw new RuntimeException('In-place append must create a missing regular file, even for empty content.',previous:$failure);
            }
            same(true,$f->exists()); same('',$f->read());
            clearstatcache(true); same(0600,fileperms($base.'/f')&0777);
            $f->write('base'); chmod($base.'/f',0640); clearstatcache(true);
            $inode=stat($base.'/f')['ino']; $old=$f->readStream();
            $f->append("\0tail",AppendMode::InPlace); same("base\0tail",$f->read());
            same("base\0tail",$old->getContents());$old->close();
            clearstatcache(true);same($inode,stat($base.'/f')['ino']);same(0640,fileperms($base.'/f')&0777);
            $f->append('',AppendMode::InPlace);clearstatcache(true);same($inode,stat($base.'/f')['ino']);same("base\0tail",$f->read());
            $f->append('atomic'); clearstatcache(true); same(false,$inode===stat($base.'/f')['ino']); same("base\0tailatomic",$f->read());
            same([],iterator_to_array($fs->stagingNames(),false));

            // Demonstrate O(appended bytes) native writes without timing assumptions.
            $large=fopen($base.'/large','x+b');ftruncate($large,16*1024*1024);fclose($large);
            clearstatcache(true);$inode=stat($base.'/large')['ino'];
            $appendWriteBytes=0;$appendWriteCalls=0;$appendShortWrite=false;
            $fs->file('large')->append('END',AppendMode::InPlace);
            same(3,$appendWriteBytes);same(1,$appendWriteCalls);unset($appendWriteBytes);
            clearstatcache(true);same($inode,stat($base.'/large')['ino']);same(16*1024*1024+3,$fs->file('large')->metadata()->size);
            same('END',$fs->file('large')->readRange(16*1024*1024,3));$fs->file('large')->delete();

            // A short write followed by failure is explicitly not an atomic rollback.
            $f->write('old');$appendWriteBytes=0;$appendWriteCalls=0;$appendShortWrite=true;
            $error=fails(InPlaceAppendException::class,static fn()=>$f->append('12345',AppendMode::InPlace));
            same(3,$error->originalSize);same(5,$error->requestedBytes);same(2,$appendWriteCalls);
            unset($appendWriteBytes);same('old12',$f->read());same([],iterator_to_array($fs->stagingNames(),false));
            $appendFlushFail=true;
            $error=fails(InPlaceAppendException::class,static fn()=>$f->append('F',AppendMode::InPlace));
            unset($appendFlushFail);same(5,$error->originalSize);same(1,$error->requestedBytes);same('old12F',$f->read());
            $appendCloseFail=true;
            $error=fails(MutationCleanupException::class,static fn()=>$f->append('C',AppendMode::InPlace));
            unset($appendCloseFail);same(true,$error->committed);same('old12FC',$f->read());
            $appendCloseFail=true;$appendWriteBytes=0;$appendWriteCalls=0;$appendShortWrite=true;
            $error=fails(MutationCleanupException::class,static fn()=>$f->append('12345',AppendMode::InPlace));
            unset($appendCloseFail,$appendWriteBytes);same(null,$error->committed);same(true,$error->operationFailure instanceof InPlaceAppendException);same(true,$error->cleanupFailure instanceof WriteException);same('old12FC12',$f->read());
            $f->append('OK',AppendMode::InPlace);same('old12FC12OK',$f->read());

            // Existing data needs a file fsync, not a namespace rename or directory fsync.
            $synced=new WritableLocalFilesystem($base,$factory,publicationMode:FilePublicationMode::Synced);
            $appendSyncEvents=[];$synced->file('f')->append('S',AppendMode::InPlace);same(['file'],$appendSyncEvents);
            $appendSyncEvents=[];$synced->file('f')->append('',AppendMode::InPlace);same([],$appendSyncEvents);
            $appendSyncEvents=[];$appendSyncFail=true;
            $error=fails(PublicationSyncException::class,static fn()=>$synced->file('f')->append('X',AppendMode::InPlace));
            unset($appendSyncFail);same(true,$error->published);same(['file'],$appendSyncEvents);same('old12FC12OKSX',$f->read());
            $appendSyncEvents=[];$synced->file('new')->append('new',AppendMode::InPlace);same(['file','dir','dir'],$appendSyncEvents);same('new',$fs->file('new')->read());$fs->file('new')->delete();

            $fs->directory('dir')->create();fails(EntryTypeMismatchException::class,static fn()=>$fs->file('dir')->append('',AppendMode::InPlace));
            fails(EntryNotFoundException::class,static fn()=>$fs->file('missing/f')->append('x',AppendMode::InPlace));
            symlink($base.'/f',$base.'/link');fails(UnsafeEntryException::class,static fn()=>$fs->file('link')->append('x',AppendMode::InPlace));unlink($base.'/link');
            link($base.'/f',$base.'/hard');fails(UnsafeEntryException::class,static fn()=>$fs->file('f')->append('x',AppendMode::InPlace));unlink($base.'/hard');
            $lock=fopen($base,'rb');same(true,flock($lock,LOCK_EX|LOCK_NB));
            try{fails(MutationBusyException::class,static fn()=>$f->append('x',AppendMode::InPlace));}finally{fclose($lock);}
            same('old12FC12OKSX',$f->read());
            if(function_exists('posix_geteuid')&&posix_geteuid()!==0){
                chmod($base.'/f',0400);try{fails(WriteException::class,static fn()=>$f->append('x',AppendMode::InPlace));same('old12FC12OKSX',$f->read());}finally{chmod($base.'/f',0600);}
                chmod($base.'/f',0200);try{$f->append('W',AppendMode::InPlace);clearstatcache(true);same(0200,fileperms($base.'/f')&0777);}finally{chmod($base.'/f',0600);}
                same('old12FC12OKSXW',$f->read());
            }
            $f->delete();$fs->directory('dir')->delete();

            // Independent processes must not lose/interleave any cooperating append records.
            if(!function_exists('proc_open'))throw new RuntimeException('Append tests require proc_open.');
            $fs->file('race')->write('');$workers=[];
            try{
                foreach(['A','B'] as $value){
                    $child=proc_open([PHP_BINARY,'-r','require $argv[1];$fs=new Componenta\Filesystem\Local\WritableLocalFilesystem($argv[2],$factories[0],lockWaitMilliseconds:2000);for($i=0;$i<32;++$i)$fs->file("race")->append(str_repeat($argv[3],16),Componenta\Filesystem\Local\AppendMode::InPlace);',__DIR__.'/bootstrap.php',$base,$value],[['pipe','r'],['pipe','w'],['pipe','w']],$channels);
                    if(!is_resource($child))throw new RuntimeException('Cannot start append worker.');$workers[]=[$child,$channels];
                }
                foreach($workers as [$child,$channels]){foreach($channels as $pipe)fclose($pipe);same(0,proc_close($child));}
                $workers=[];
            }finally{foreach($workers as [$child,$channels]){foreach($channels as $pipe)if(is_resource($pipe))fclose($pipe);if(is_resource($child)){proc_terminate($child,9);proc_close($child);}}}
            $records=str_split($fs->file('race')->read(),16);same(64,count($records));
            $counts=array_count_values($records);ksort($counts,SORT_STRING);same([str_repeat('A',16)=>32,str_repeat('B',16)=>32],$counts);
            $fs->file('race')->delete();same(['.','..'],scandir($base));
        }
        printf("PASS in-place append: %d checks (%d stream factory variants)\n",$checks,count($factories));
    } finally { removeTree($base); }
}
