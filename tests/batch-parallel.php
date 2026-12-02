<?php

declare(strict_types=1);

use Componenta\Filesystem\{StoragePath,WriteMode};
use Componenta\Filesystem\Exception\EntryAlreadyExistsException;
use Componenta\Filesystem\Local\{FileMutationLockMode,WritableLocalFilesystem};
use Componenta\Filesystem\Local\Exception\MutationBusyException;

require __DIR__.'/bootstrap.php';
$root=sys_get_temp_dir().'/componenta-batch-parallel-'.bin2hex(random_bytes(12));
mkdir($root,0700);
try {
    foreach (FileMutationLockMode::cases() as $mode) {
        $native=$root.'/case';mkdir($native,0700);
        try {
            $fs=new WritableLocalFilesystem($native,$factories[0],fileMutationLockMode:$mode);
            $dir=$fs->directory('work');$dir->create();
            $fs->directory('other')->create();
            $p=proc_open([PHP_BINARY,__DIR__.'/batch-worker.php',$native,$mode->name],[['pipe','r'],['pipe','w'],['pipe','w']],$pipes);
            if(!is_resource($p))throw new RuntimeException('Cannot start batch worker.');
            $completed=false;
            try {
                stream_set_timeout($pipes[1],5);
                same("ready\n",fgets($pipes[1]));
                // The worker has completed the one absence scan, and the first
                // publication has not yet occurred. Every overlapping writer
                // must be excluded until the whole batch releases admission.
                same(false,$dir->file('one')->exists());
                same(false,$dir->file('two')->exists());
                fails(MutationBusyException::class,static fn()=>$dir->file('one')->writeWithMode('competitor',WriteMode::Create));
                fails(MutationBusyException::class,static fn()=>$dir->file('two')->write('competitor'));
                fails(MutationBusyException::class,static fn()=>$dir->createFiles([['other','x']]));
                fails(MutationBusyException::class,static fn()=>$dir->moveTo(new StoragePath('moved')));
                fails(MutationBusyException::class,static fn()=>$dir->deleteRecursively());
                fwrite($pipes[0],"go\n");fflush($pipes[0]);
                same("written\n",fgets($pipes[1]));
                $completed=true;
            } finally {
                if(!$completed)proc_terminate($p,9);
                foreach($pipes as $pipe)fclose($pipe);
                $exit=proc_close($p);
                if($completed)same(0,$exit);
            }
            same('1',$dir->file('one')->read());same('2',$dir->file('two')->read());
            fails(EntryAlreadyExistsException::class,static fn()=>$dir->createFiles([['three','3'],['two','changed']]));
            same(false,$dir->file('three')->exists());
            $dir->createFiles([['three','3']]);same('3',$dir->file('three')->read());
            same([],iterator_to_array($fs->stagingNames('work'),false));
        } finally {removeTree($native);}
    }
    printf("PASS batched cross-process admission: %d checks\n",$checks);
} finally {removeTree($root);}
