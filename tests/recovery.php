<?php

declare(strict_types=1);

namespace Componenta\Filesystem\Local {
    function unlink(string $path): bool
    {
        if (isset($GLOBALS['recoveryFailAt']) && ++$GLOBALS['recoveryDeleteCalls'] === $GLOBALS['recoveryFailAt']) return false;
        return \unlink($path);
    }
}

namespace {
    use Componenta\Filesystem\StoragePath;
    use Componenta\Filesystem\Exception\{InvalidPathException, TraversalLimitExceededException};
    use Componenta\Filesystem\Local\Exception\{MutationBusyException, MutationCleanupException, UnsafeEntryException};
    use Componenta\Filesystem\Local\{LocalStaging, WritableLocalFilesystem};

    require __DIR__.'/bootstrap.php';
    if (!function_exists('proc_open')) throw new RuntimeException('Recovery tests require proc_open.');
    $base = sys_get_temp_dir().'/componenta-recovery-'.bin2hex(random_bytes(12)); mkdir($base,0700);
    try {
        foreach ($factories as $factory) {
            $fs = new WritableLocalFilesystem($base, $factory);
            same(null, $fs->root->parent);
            same('', $fs->directory('a')->parent->path->value);
            $fs->directory('a')->create(); $fs->directory('source')->create();
            $fs->file('source/data')->write('tree-data');
            foreach (['before', 'after', 'tree-before', 'tree'] as $phase) {
                $fs->file('a/file')->write('old content');
                $worker = proc_open([PHP_BINARY, __DIR__.'/recovery-worker.php', $base, $phase], [['pipe','r'],['pipe','w'],['pipe','w']], $pipes);
                if (!is_resource($worker)) throw new RuntimeException('Cannot start crash worker.');
                $killed = false;
                try {
                    stream_set_timeout($pipes[1],5);
                    same("ready\n",fgets($pipes[1]));
                    $names = iterator_to_array($fs->stagingNames('a'), false);
                    same(1,count($names)); $name=$names[0];
                    same([$name], iterator_to_array($fs->stagingNames(new StoragePath('a')), false));
                    fails(MutationBusyException::class, static fn() => $fs->recoverStaging(new StoragePath('a'), $name));
                    same(true,LocalStaging::isName($name));
                    same(LocalStaging::marker($name),file_get_contents($base.'/a/'.$name.'/owner'));
                    fails(MutationBusyException::class,static fn()=>$fs->recoverStaging('a',$name));
                    same(true,is_dir($base.'/a/'.$name));
                    same($phase==='after'?'new content':'old content',$fs->file('a/file')->read());
                    if ($phase==='tree') same('tree-data',$fs->file('a/tree/data')->read());
                    if ($phase==='tree-before') same(false,$fs->directory('a/tree')->exists());
                    same(true,proc_terminate($worker,9)); $killed=true;
                } finally {
                    if (!$killed) proc_terminate($worker,9);
                    foreach ($pipes as $pipe) fclose($pipe);
                    proc_close($worker);
                }
                same(true,$fs->recoverStaging('a',$name));
                same(false,$fs->recoverStaging('a',$name));
                same([],iterator_to_array($fs->stagingNames('a'),false));
                same($phase==='after'?'new content':'old content',$fs->file('a/file')->read());
                if ($phase==='tree') same('tree-data',$fs->file('a/tree/data')->read());
                if ($phase==='tree-before') same(false,$fs->directory('a/tree')->exists());
            }
            $fs->file('a/file')->delete(); $fs->directory('a/tree')->deleteRecursively();
            $parent=$base.'/a';
            $legacy='.componenta-tmp-'.str_repeat('a',32); mkdir($parent.'/'.$legacy,0700);
            fails(UnsafeEntryException::class,static fn()=>$fs->recoverStaging('a',$legacy));
            same(true,is_dir($parent.'/'.$legacy)); rmdir($parent.'/'.$legacy);
            foreach (['../source','/tmp','a/b','.componenta-tmp-v1-'.str_repeat('A',32)] as $bad) {
                fails(UnsafeEntryException::class,static fn()=>$fs->recoverStaging('a',$bad));
            }
            $name=LocalStaging::PREFIX.str_repeat('b',32); $path=$parent.'/'.$name;
            mkdir($path,0700); fails(UnsafeEntryException::class,static fn()=>$fs->recoverStaging('a',$name)); rmdir($path);
            symlink($base.'/source',$path); fails(UnsafeEntryException::class,static fn()=>$fs->recoverStaging('a',$name)); unlink($path);
            same('tree-data',$fs->file('source/data')->read());
            LocalStaging::create($path);
            file_put_contents($path.'/owner','wrong'); fails(UnsafeEntryException::class,static fn()=>$fs->recoverStaging('a',$name));
            // An equal-length forgery passes the size check but must fail the signature check.
            $signature=LocalStaging::marker($name);
            $forged='X'.substr($signature,1);
            same(strlen($signature),strlen($forged));
            file_put_contents($path.'/owner',$forged);
            fails(UnsafeEntryException::class,static fn()=>$fs->recoverStaging('a',$name));
            same($forged,file_get_contents($path.'/owner'));
            file_put_contents($path.'/owner',$signature);
            file_put_contents($path.'/foreign','keep'); fails(UnsafeEntryException::class,static fn()=>$fs->recoverStaging('a',$name)); same('keep',file_get_contents($path.'/foreign')); unlink($path.'/foreign');
            chmod($path,0755); fails(UnsafeEntryException::class,static fn()=>$fs->recoverStaging('a',$name)); chmod($path,0700);
            chmod($path.'/owner',0644); fails(UnsafeEntryException::class,static fn()=>$fs->recoverStaging('a',$name)); chmod($path.'/owner',0600);
            mkdir($path.'/data',0700); mkdir($path.'/data/sub',0700);
            file_put_contents($path.'/data/sub/file','partial'); chmod($path.'/data/sub/file',0600);
            symlink($base.'/source/data',$path.'/data/link'); fails(UnsafeEntryException::class,static fn()=>$fs->recoverStaging('a',$name)); same(true,is_file($path.'/data/sub/file')); unlink($path.'/data/link');
            link($base.'/source/data',$path.'/data/hard'); fails(UnsafeEntryException::class,static fn()=>$fs->recoverStaging('a',$name)); unlink($path.'/data/hard');
            if (function_exists('posix_mkfifo')) { posix_mkfifo($path.'/data/fifo',0600); fails(UnsafeEntryException::class,static fn()=>$fs->recoverStaging('a',$name)); unlink($path.'/data/fifo'); }
            mkdir($path.'/data/.componenta-tmp-foreign',0700); fails(UnsafeEntryException::class,static fn()=>$fs->recoverStaging('a',$name)); rmdir($path.'/data/.componenta-tmp-foreign');
            file_put_contents($path.'/data/invalid:name','invalid'); chmod($path.'/data/invalid:name',0600); fails(InvalidPathException::class,static fn()=>$fs->recoverStaging('a',$name)); unlink($path.'/data/invalid:name');
            fails(InvalidArgumentException::class,static fn()=>$fs->recoverStaging('a',$name,0));
            fails(TraversalLimitExceededException::class,static fn()=>$fs->recoverStaging('a',$name,2)); same(true,is_file($path.'/data/sub/file'));
            $recoveryDeleteCalls=0; $recoveryFailAt=1;
            $error=fails(MutationCleanupException::class,static fn()=>$fs->recoverStaging('a',$name)); same(false,$error->committed); same(true,is_file($path.'/owner'));
            unset($recoveryFailAt);
            file_put_contents($path.'/data/another','keep'); chmod($path.'/data/another',0600);
            $recoveryDeleteCalls=0; $recoveryFailAt=2;
            $error=fails(MutationCleanupException::class,static fn()=>$fs->recoverStaging('a',$name)); same(null,$error->committed); same(true,is_file($path.'/owner'));
            unset($recoveryFailAt);
            same(true,$fs->recoverStaging('a',$name,3)); same(false,is_dir($path)); same('tree-data',$fs->file('source/data')->read());
            // Marker-only remnants are safe to remove; empty unmarked containers are not.
            LocalStaging::create($path);
            try {
                same(true,$fs->recoverStaging('a',$name));
            } catch (Throwable $failure) {
                throw new RuntimeException('Empty recovery plan must terminate without accessing an element.',previous:$failure);
            }
            same([],iterator_to_array($fs->stagingNames('a'),false));
            $fs->directory('a')->delete(); $fs->directory('source')->deleteRecursively();
        }
        printf("PASS staging recovery: %d checks (%d stream factory variants)\n",$checks,count($factories));
    } finally { unset($recoveryFailAt); removeTree($base); }
}
