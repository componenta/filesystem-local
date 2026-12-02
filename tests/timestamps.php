<?php

declare(strict_types=1);

namespace Componenta\Filesystem\Local {
    function touch(string $path, ?int $mtime = null, ?int $atime = null): bool
    {
        $GLOBALS['timestampTouchCalls'] = ($GLOBALS['timestampTouchCalls'] ?? 0) + 1;
        if ($GLOBALS['timestampTouchFail'] ?? false) return false;
        if ($GLOBALS['timestampClamp'] ?? false) return \touch($path, $mtime + 1, $atime);
        return \touch($path, $mtime, $atime);
    }
    function fopen(string $filename, string $mode)
    {
        if ($mode === 'rb' && $filename === ($GLOBALS['timestampOpenFail'] ?? null)) return false;
        return \fopen($filename, $mode);
    }
    function fsync($handle): bool
    {
        $GLOBALS['timestampSyncEvents'][] = stream_get_meta_data($handle)['uri'];
        if ($GLOBALS['timestampSyncFail'] ?? false) return false;
        return \fsync($handle);
    }
    function fclose($handle): bool
    {
        $fail = ($GLOBALS['timestampCloseFail'] ?? null) === stream_get_meta_data($handle)['uri'];
        $ok = \fclose($handle);
        return $fail ? false : $ok;
    }
}

namespace {
    use Componenta\Filesystem\{StoragePath, TimestampWritableEntryInterface};
    use Componenta\Filesystem\Exception\{EntryNotFoundException, WriteException};
    use Componenta\Filesystem\Local\{FileMutationLockMode, FilePublicationMode, LocalFilesystem, WritableLocalFilesystem};
    use Componenta\Filesystem\Local\Exception\{MutationBusyException, MutationCleanupException, PublicationSyncException, TimestampUpdateException, UnsafeEntryException};
    use Componenta\Filesystem\Tests\Contract\TimestampMutationContract;

    require __DIR__.'/bootstrap.php';
    require dirname((new ReflectionClass(StoragePath::class))->getFileName(),2).'/tests/Contract/TimestampMutationContract.php';
    $base = sys_get_temp_dir().'/componenta-timestamps-'.bin2hex(random_bytes(12));
    mkdir($base,0700);
    try {
        foreach ($factories as $factory) {
            foreach ([FileMutationLockMode::PerDirectory,FileMutationLockMode::Striped,FileMutationLockMode::Hierarchical] as $mode) {
                $root=$base.'/root';mkdir($root,0700);
                $atomic=new WritableLocalFilesystem($root,$factory,fileMutationLockMode:$mode);
                $synced=new WritableLocalFilesystem($root,$factory,publicationMode:FilePublicationMode::Synced,fileMutationLockMode:$mode);
                $readonly=new LocalFilesystem($root,$factory);
                same(false,$readonly->root instanceof TimestampWritableEntryInterface);
                same(false,$readonly->file('f') instanceof TimestampWritableEntryInterface);
                $timestampSyncEvents=[];
                TimestampMutationContract::verify($atomic,false,same(...),fails(...));
                same([],$timestampSyncEvents);
                $atomic->directory('timestamps')->deleteRecursively();
                TimestampMutationContract::verify($synced,false,same(...),fails(...));
                $atomic->directory('timestamps')->deleteRecursively();

                $mtime=new DateTimeImmutable('@1700000000');
                $atime=new DateTimeImmutable('@1600000000');
                $newMtime=new DateTimeImmutable('@1700000001');
                $newAtime=new DateTimeImmutable('@1600000001');
                $atomic->directory('d')->create();$atomic->file('d/f')->write('payload');
                $file=$atomic->file('d/f');$syncFile=$synced->file('d/f');
                $directory=$atomic->directory('d');
                $timestampSyncEvents=[];
                $file->setTimestamps($mtime,$atime);
                same([],$timestampSyncEvents);
                same(1700000000,$file->metadata()->modifiedAt->getTimestamp());
                same(1600000000,$file->metadata()->accessedAt->getTimestamp());
                clearstatcache(true);$inode=stat($root.'/d/f')['ino'];$permissions=fileperms($root.'/d/f')&0777;
                $timestampSyncEvents=[];
                $syncFile->setTimestamps($newMtime,$newAtime);
                same([$root.'/d/f'],$timestampSyncEvents);
                clearstatcache(true);same($inode,stat($root.'/d/f')['ino']);same($permissions,fileperms($root.'/d/f')&0777);
                same(1700000001,$file->metadata()->modifiedAt->getTimestamp());
                same(1600000001,$file->metadata()->accessedAt->getTimestamp());
                $timestampSyncEvents=[];
                $synced->directory('d')->setTimestamps($mtime,$atime);
                same([$root.'/d'],$timestampSyncEvents);
                same(1700000000,$directory->metadata()->modifiedAt->getTimestamp());
                same(1600000000,$directory->metadata()->accessedAt->getTimestamp());
                $timestampSyncEvents=[];
                $synced->root->setTimestamps($mtime,$atime);
                same([$root],$timestampSyncEvents);
                same(1700000000,$synced->root->metadata()->modifiedAt->getTimestamp());
                same(1600000000,$synced->root->metadata()->accessedAt->getTimestamp());

                // Permission/open refusal in Synced mode must precede touch.
                $timestampTouchCalls=0;$timestampOpenFail=$root.'/d/f';$timestampSyncEvents=[];
                try {
                    fails(WriteException::class,static fn()=>$syncFile->setTimestamps($mtime,$atime));
                    same(0,$timestampTouchCalls);same([],$timestampSyncEvents);
                    same(1700000001,$file->metadata()->modifiedAt->getTimestamp());
                } finally {unset($timestampOpenFail);}
                $timestampTouchFail=true;$timestampSyncEvents=[];
                try {
                    fails(WriteException::class,static fn()=>$syncFile->setTimestamps($mtime,$atime));
                    same([],$timestampSyncEvents);
                    same(1700000001,$file->metadata()->modifiedAt->getTimestamp());
                } finally {unset($timestampTouchFail);}
                // A successful syscall can still return a clamped timestamp.
                $timestampClamp=true;$timestampSyncEvents=[];
                try {
                    $e=fails(TimestampUpdateException::class,static fn()=>$syncFile->setTimestamps($mtime,$atime));
                    same(false,$e->confirmed);same('d/f',$e->path->value);
                    same(true,$e->getPrevious() instanceof WriteException);same([],$timestampSyncEvents);
                    same(1700000001,$file->metadata()->modifiedAt->getTimestamp());
                    same(1600000000,$file->metadata()->accessedAt->getTimestamp());
                } finally {unset($timestampClamp);}
                // Failure after verified modification is distinct from failure to confirm.
                $timestampSyncFail=true;$timestampSyncEvents=[];
                try {
                    $e=fails(TimestampUpdateException::class,static fn()=>$syncFile->setTimestamps($mtime,$atime));
                    same(true,$e->confirmed);same('d/f',$e->path->value);
                    same(true,$e->getPrevious() instanceof PublicationSyncException);
                    same([$root.'/d/f'],$timestampSyncEvents);
                    same(1700000000,$file->metadata()->modifiedAt->getTimestamp());
                    same(1600000000,$file->metadata()->accessedAt->getTimestamp());
                } finally {unset($timestampSyncFail);}
                // Preserve both sync and cleanup errors; never imply rollback.
                $timestampSyncFail=true;$timestampCloseFail=$root.'/d/f';
                try {
                    $e=fails(MutationCleanupException::class,static fn()=>$syncFile->setTimestamps($newMtime,$newAtime));
                    same(true,$e->committed);same(true,$e->operationFailure instanceof TimestampUpdateException);
                    same(true,$e->operationFailure->confirmed);
                    same(true,$e->cleanupFailure instanceof WriteException);
                } finally {unset($timestampSyncFail,$timestampCloseFail);}
                same(1700000001,$file->metadata()->modifiedAt->getTimestamp());
                // Both directory and file timestamp changes use the ordinary lock protocol.
                $lock=fopen($root,'rb');same(true,flock($lock,LOCK_EX|LOCK_NB));
                $timestampTouchCalls=0;
                try {
                    fails(MutationBusyException::class,static fn()=>$file->setTimestamps($mtime,$atime));
                    fails(MutationBusyException::class,static fn()=>$directory->setTimestamps($mtime,$atime));
                    same(0,$timestampTouchCalls);
                } finally {fclose($lock);}
                // Missing and unsafe entries must never reach native touch.
                $timestampTouchCalls=0;
                fails(EntryNotFoundException::class,static fn()=>$atomic->file('d/missing')->setTimestamps($mtime,$atime));
                same(false,$atomic->file('d/missing')->exists());
                symlink($root.'/d/f',$root.'/d/link');
                try {
                    fails(UnsafeEntryException::class,static fn()=>$atomic->file('d/link')->setTimestamps($mtime,$atime));
                } finally {unlink($root.'/d/link');}
                link($root.'/d/f',$root.'/d/hard');
                try {
                    fails(UnsafeEntryException::class,static fn()=>$file->setTimestamps($mtime,$atime));
                } finally {unlink($root.'/d/hard');}
                same(0,$timestampTouchCalls);
                same('payload',$file->read());
                $atomic->directory('d')->deleteRecursively();
                removeTree($root);
            }
        }
        printf("PASS local timestamp mutation: %d checks (%d stream factory variants)\n",$checks,count($factories));
    } finally {unset($timestampOpenFail,$timestampTouchFail,$timestampClamp,$timestampSyncFail,$timestampCloseFail);removeTree($base);}
}
