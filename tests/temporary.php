<?php

declare(strict_types=1);

namespace Componenta\Filesystem\Local {
    function fsync($handle): bool
    {
        if ($GLOBALS['temporarySyncFail'] ?? false) return false;
        return \fsync($handle);
    }
}

namespace {
    use Componenta\Filesystem\{ExclusiveCreatableDirectoryInterface, StoragePath, TemporaryResource, TemporaryResourceState as State};
    use Componenta\Filesystem\Exception\{InvalidOperationException, TemporaryAllocationException};
    use Componenta\Filesystem\Local\{FileMutationLockMode, FilePublicationMode, LocalFilesystem, WritableLocalFilesystem};
    use Componenta\Filesystem\Local\Exception\NamespaceSyncException;
    use Componenta\Filesystem\Tests\Contract\TemporaryResourceContract;

    require __DIR__.'/bootstrap.php';
    require dirname((new ReflectionClass(StoragePath::class))->getFileName(),2).'/tests/Contract/TemporaryResourceContract.php';
    $base=sys_get_temp_dir().'/componenta-temporary-'.bin2hex(random_bytes(12)); mkdir($base,0700);
    try {
        foreach ($factories as $factory) {
            foreach ([FileMutationLockMode::PerDirectory,FileMutationLockMode::Striped,FileMutationLockMode::Hierarchical] as $mode) {
                $root=$base.'/root'; mkdir($root,0700);
                $storage=new WritableLocalFilesystem($root,$factory,fileMutationLockMode:$mode);
                TemporaryResourceContract::verify($storage,same(...),fails(...));
                $storage->directory('occupied-dir')->createExclusive();
                foreach ([\Componenta\Filesystem\Local\StreamWriteMode::Locked,\Componenta\Filesystem\Local\StreamWriteMode::Prepared] as $streamMode) {
                    $input=$factory->createStream('wrong');
                    try {
                        fails(\Componenta\Filesystem\Exception\EntryAlreadyExistsException::class,static fn()=>$storage->file('occupied-dir')->writeStream($input,streamMode:$streamMode,writeMode:\Componenta\Filesystem\WriteMode::Create));
                        same(true,$input->isReadable());
                        same(true,$storage->directory('occupied-dir')->exists());
                    } finally {$input->close();}
                }
                $storage->directory('occupied-dir')->delete();
                $readonly=new LocalFilesystem($root,$factory);
                same(false,$readonly->root instanceof ExclusiveCreatableDirectoryInterface);
                // Failed fsync after mkdir leaves a visible candidate; no automatic deletion.
                $synced=new WritableLocalFilesystem($root,$factory,publicationMode:FilePublicationMode::Synced,fileMutationLockMode:$mode);
                $temporarySyncFail=true;
                try {
                    $error=fails(TemporaryAllocationException::class,static fn()=>TemporaryResource::createDirectory($synced->root));
                    same(true,$error->getPrevious() instanceof NamespaceSyncException);
                    same(true,$error->getPrevious()->completed);
                    same(true,$storage->directory($error->path)->exists());
                } finally { unset($temporarySyncFail); }
                $storage->directory($error->path)->delete();
                $lease=TemporaryResource::createDirectory($synced->root);
                $path=$lease->entry->path;
                $temporarySyncFail=true;
                try {
                    fails(NamespaceSyncException::class,static fn()=>$lease->close());
                    same(State::CleanupFailed,$lease->state);
                    same(false,$storage->directory($path)->exists());
                } finally { unset($temporarySyncFail); }
                $storage->directory($path)->createExclusive();
                $storage->file($path->value.'/replacement')->write('keep');
                fails(InvalidOperationException::class,static fn()=>$lease->close());
                same('keep',$storage->file($path->value.'/replacement')->read());
                $storage->directory($path)->deleteRecursively();

                // Separate processes race to exclusively create the same directory.
                if (!function_exists('proc_open')) throw new RuntimeException('Temporary directory race requires proc_open.');
                $workers=[];
                $modeName=match($mode) { FileMutationLockMode::Striped=>'striped',FileMutationLockMode::Hierarchical=>'hierarchical',default=>'legacy' };
                try {
                    for($i=0;$i<2;++$i) {
                        $child=proc_open([PHP_BINARY,__DIR__.'/temporary-worker.php',$root,$modeName],[['pipe','r'],['pipe','w'],['pipe','w']],$channels);
                        if(!is_resource($child))throw new RuntimeException('Cannot start exclusive mkdir worker.');
                        $workers[]=[$child,$channels]; stream_set_timeout($channels[1],5);
                        same("ready\n",fgets($channels[1]));
                    }
                    foreach($workers as [,$channels]) { fwrite($channels[0],"go\n"); fflush($channels[0]); }
                    $outcomes=[];
                    foreach($workers as [,$channels]) $outcomes[]=fgets($channels[1]);
                    sort($outcomes,SORT_STRING);
                    same(["created\n","exists\n"],$outcomes);
                    same(true,$storage->directory('race')->exists());
                } finally {
                    foreach($workers as [$child,$channels]) {
                        foreach($channels as $pipe) fclose($pipe);
                        if(proc_get_status($child)['running'])proc_terminate($child,9);
                        proc_close($child);
                    }
                }
                $storage->directory('race')->delete();
                same([],iterator_to_array($storage->stagingNames(),false));
                removeTree($root);
            }
        }
        printf("PASS temporary local resources: %d checks (%d stream factory variants)\n",$checks,count($factories));
    } finally { unset($temporarySyncFail); removeTree($base); }
}
