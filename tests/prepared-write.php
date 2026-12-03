<?php

declare(strict_types=1);

namespace Componenta\Filesystem\Local {
    function fsync($handle): bool
    {
        if (isset($GLOBALS['preparedSyncEvents'])) {
            $GLOBALS['preparedSyncEvents'][] = stream_get_meta_data($handle)['uri'];
            if (count($GLOBALS['preparedSyncEvents']) === $GLOBALS['preparedSyncFailAt']) return false;
        }
        return \fsync($handle);
    }
}

namespace {
    use Componenta\Filesystem\Exception\{EntryAlreadyExistsException, EntryNotFoundException, InvalidOperationException, SizeLimitExceededException};
    use Componenta\Filesystem\Local\{FileMutationLockMode, FilePublicationMode, LocalFileLocks, LocalMutation, LocalNamespace, StreamWriteMode, TreeDeletionSyncMode, WritableLocalFilesystem};
    use Componenta\Filesystem\Local\Exception\{MutationBusyException, PublicationSyncException};
    use Componenta\Filesystem\{StoragePath, WriteMode};

    require __DIR__.'/bootstrap.php';
    if (!function_exists('proc_open')) throw new RuntimeException('Prepared write tests require proc_open.');
    $base = sys_get_temp_dir().'/componenta-prepared-'.bin2hex(random_bytes(12)); mkdir($base, 0700);
    try {
        // Public file handles reject the root at construction. Exercise the
        // internal prepared admission too, with an input that must stay idle.
        // Its null-parent branch must enter ordinary root validation rather
        // than dereference a nonexistent parent.
        $ns=new LocalNamespace($base);
        $mutation=new LocalMutation($ns,FilePublicationMode::Atomic,0,null,TreeDeletionSyncMode::PerEntry,FileMutationLockMode::PerDirectory);
        $consumed=false;
        $chunks=(static function()use(&$consumed):Generator{$consumed=true;yield 'unexpected';})();
        try {
            $mutation->writePrepared(new StoragePath(),$chunks,WriteMode::Upsert);
            throw new RuntimeException('Prepared write unexpectedly accepted the root.');
        } catch (Throwable $failure) {
            same(true,$failure instanceof InvalidOperationException,'Expected invalid root operation; got '.$failure::class);
        }
        same(false,$consumed);
        same(['.','..'],scandir($base));
        foreach ($factories as $factory) {
            foreach ([FileMutationLockMode::PerDirectory, FileMutationLockMode::Striped] as $lockMode) {
                $root = $base.'/root'; mkdir($root, 0700);
                $storage = new WritableLocalFilesystem($root, $factory, fileMutationLockMode: $lockMode);
                $storage->directory('a')->create(); $storage->file('a/file')->write('old');
                // The worker is stopped inside input read. No destination lock should be held.
                foreach (['upsert', 'create', 'replace', 'busy', 'kill'] as $scenario) {
                    $path = $scenario === 'create' ? 'a/new' : 'a/file';
                    if ($scenario !== 'create') $storage->file($path)->write('old');
                    $mode = $lockMode === FileMutationLockMode::Striped ? 'striped' : 'legacy';
                    $p = proc_open([PHP_BINARY, __DIR__.'/prepared-worker.php', $root, $path, $mode, in_array($scenario, ['upsert','create','replace'], true) ? $scenario : 'upsert'], [['pipe','r'],['pipe','w'],['pipe','w']], $pipes);
                    if (!is_resource($p)) throw new RuntimeException('Cannot start prepared writer.');
                    $completed = false; $external = null;
                    try {
                        stream_set_timeout($pipes[1],5); same("ready\n", fgets($pipes[1]), 'Worker paused during preparation');
                        $names = iterator_to_array($storage->stagingNames('a'), false); same(1,count($names));
                        // Both strategies permit mutation of the very same destination before admission.
                        if ($scenario === 'create') $storage->file($path)->writeWithMode('competitor',WriteMode::Create);
                        elseif ($scenario === 'replace') $storage->file($path)->delete();
                        else $storage->file($path)->write('competitor');
                        fails(MutationBusyException::class, static fn() => $storage->directory('a')->deleteRecursively());
                        fails(MutationBusyException::class, static fn() => $storage->recoverStaging('a',$names[0]));
                        if ($scenario === 'kill') {
                            same(true,proc_terminate($p,9));
                        } else {
                            if ($scenario === 'busy') {
                                $native = $lockMode === FileMutationLockMode::Striped
                                    ? $root.'/'.LocalFileLocks::NAME.'/'.LocalFileLocks::stripe(new StoragePath($path)) : $root.'/a';
                                $external = fopen($native,'rb'); same(true,flock($external,LOCK_EX|LOCK_NB));
                            }
                            fwrite($pipes[0],"go\n"); fflush($pipes[0]);
                            $expected = match ($scenario) {'create'=>'exists','replace'=>'missing','busy'=>'late-busy',default=>'written'};
                            same($expected.":16:1\n",fgets($pipes[1])); $completed=true;
                        }
                    } finally {
                        if (!$completed) proc_terminate($p,9);
                        foreach ($pipes as $pipe) fclose($pipe);
                        $exit = proc_close($p);
                        if (is_resource($external)) fclose($external);
                        if ($completed) same(0,$exit);
                    }
                    if ($scenario === 'kill') {
                        same(true,$storage->recoverStaging('a',$names[0]));
                        same(false,$storage->recoverStaging('a',$names[0]));
                    }
                    same([],iterator_to_array($storage->stagingNames('a'),false));
                    if ($scenario === 'replace') same(false,$storage->file($path)->exists());
                    else same($scenario === 'upsert' ? 'prepared-content' : 'competitor',$storage->file($path)->read());
                }
                // Invalid input/limit fails without changing existing contents.
                $file = $storage->file('a/file');
                $input = $factory->createStream(str_repeat('x',65537));
                try {
                    fails(SizeLimitExceededException::class,static fn()=>$file->writeStream($input,65536,StreamWriteMode::Prepared));
                    same('competitor',$file->read()); same(true,$input->isReadable());
                } finally {$input->close();}
                same([],iterator_to_array($storage->stagingNames('a'),false));
                // Conditional locked mode still rejects a conflict before consuming input.
                $input = $factory->createStream('blocked');
                try {
                    fails(EntryAlreadyExistsException::class,static fn()=>$file->writeStream($input,writeMode:WriteMode::Create)); same(0,$input->tell());
                    fails(EntryNotFoundException::class,static fn()=>$storage->file('missing/file')->writeStream($input,streamMode:StreamWriteMode::Prepared)); same(0,$input->tell());
                } finally {$input->close();}
                // Root-level Prepared falls back to original full-lock admission.
                $rootLock=fopen($root,'rb'); same(true,flock($rootLock,LOCK_SH|LOCK_NB));
                $input=$factory->createStream('root');
                try {
                    fails(MutationBusyException::class,static fn()=>$storage->file('file')->writeStream($input,streamMode:StreamWriteMode::Prepared)); same(0,$input->tell());
                } finally {$input->close();fclose($rootLock);}
                $input=$factory->createStream('root');
                try {$storage->file('file')->writeStream($input,streamMode:StreamWriteMode::Prepared);same('root',$storage->file('file')->read());} finally {$input->close();}
                // Sync ordering and failure state must match ordinary staged writes.
                $synced=new WritableLocalFilesystem($root,$factory,publicationMode:FilePublicationMode::Synced,fileMutationLockMode:$lockMode);
                foreach ([1,2,3,-1] as $at) {
                    $file->write('before'); $preparedSyncEvents=[]; $preparedSyncFailAt=$at;
                    $input=$factory->createStream('after');
                    try {
                        if ($at > 0) {
                            $error=fails(PublicationSyncException::class,static fn()=>$synced->file('a/file')->writeStream($input,streamMode:StreamWriteMode::Prepared));
                            same($at>1,$error->published);
                        } else $synced->file('a/file')->writeStream($input,streamMode:StreamWriteMode::Prepared);
                        same($at===1?'before':'after',$file->read()); same($at>0?$at:3,count($preparedSyncEvents));
                        same(true,$input->isReadable()); same([],iterator_to_array($storage->stagingNames('a'),false));
                    } finally {$input->close(); unset($preparedSyncEvents);}
                }
                removeTree($root);
            }
        }
        printf("PASS prepared writes: %d checks (%d stream factory variants)\n",$checks,count($factories));
    } finally {removeTree($base);}
}
