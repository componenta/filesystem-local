<?php

declare(strict_types=1);

use Componenta\Filesystem\Exception\{InvalidOperationException, InvalidPathException};
use Componenta\Filesystem\Local\{FileMutationLockMode, LocalFileLocks, LocalFilesystem, StreamWriteMode, WritableLocalFilesystem};
use Componenta\Filesystem\Local\Exception\{MutationBusyException, UnsafeEntryException};
use Componenta\Filesystem\{StoragePath, WriteMode};

require __DIR__.'/bootstrap.php';
if (!function_exists('proc_open')) throw new RuntimeException('Hierarchical lock tests require proc_open.');

/** Pause a native worker after admission; guarantee release or termination on test failure. */
function whileWorker(string $root, string $operation, string $path, string $argument, callable $during, ?string $expected): void
{
    $p = proc_open([PHP_BINARY, __DIR__.'/hierarchy-worker.php', $root, $operation, $path, $argument], [['pipe','r'],['pipe','w'],['pipe','w']], $pipes);
    if (!is_resource($p)) throw new RuntimeException('Cannot start hierarchical worker.');
    $completed = false;
    try {
        stream_set_timeout($pipes[1], 5);
        same("ready\n", fgets($pipes[1]), 'Worker ready');
        $during();
        if ($expected === null) {
            same(true, proc_terminate($p, 9));
        } else {
            fwrite($pipes[0], "go\n"); fflush($pipes[0]);
            same($expected, fgets($pipes[1]));
            $completed = true;
        }
    } finally {
        if (!$completed) proc_terminate($p, 9);
        foreach ($pipes as $pipe) fclose($pipe);
        $exit = proc_close($p);
        if ($completed) same(0, $exit);
    }
}

$base = sys_get_temp_dir().'/componenta-hierarchy-'.bin2hex(random_bytes(12)); mkdir($base, 0700);
try {
    foreach ($factories as $factory) {
        $root = $base.'/root'; mkdir($root, 0700);
        $legacy = new WritableLocalFilesystem($root, $factory);
        $make = static fn() => new WritableLocalFilesystem($root, $factory, fileMutationLockMode: FileMutationLockMode::Hierarchical);
        $legacy->file('existing')->write('old');
        fails(InvalidOperationException::class, $make);
        same(['.', '..', 'existing'], scandir($root));
        $legacy->file('existing')->delete();
        $lock = fopen($root, 'rb'); same(true, flock($lock, LOCK_SH|LOCK_NB));
        try { fails(MutationBusyException::class, $make); same(['.','..'],scandir($root)); }
        finally { fclose($lock); }
        $fs = $make();
        $pool = $root.'/'.LocalFileLocks::HIERARCHICAL_NAME;
        same(259, count(scandir($pool)));
        same([], paths($fs->root)); same([], iterator_to_array($fs->stagingNames(), false));
        same(FileMutationLockMode::Hierarchical, $fs->fileMutationLockMode);
        fails(UnsafeEntryException::class, static fn() => new WritableLocalFilesystem($root,$factory));
        fails(UnsafeEntryException::class, static fn() => new WritableLocalFilesystem($root,$factory,fileMutationLockMode:FileMutationLockMode::Striped));
        fails(UnsafeEntryException::class, static fn() => $legacy->file('existing')->write('bad'));
        fails(UnsafeEntryException::class, static fn() => $legacy->directory('bad')->create());
        $input = $factory->createStream('blocked');
        try { fails(UnsafeEntryException::class, static fn() => $legacy->file('a/file')->writeStream($input,streamMode:StreamWriteMode::Prepared)); same(0,$input->tell()); }
        finally { $input->close(); }
        fails(InvalidPathException::class, static fn() => $fs->directory(LocalFileLocks::HIERARCHICAL_NAME)->exists());
        fails(UnsafeEntryException::class, static fn() => $fs->recoverStaging('',LocalFileLocks::HIERARCHICAL_NAME));
        $ro = new LocalFilesystem($root,$factory);
        same([],paths($ro->root));
        $fs->directory('a/nested')->create(true); $fs->directory('a/branch')->create(); $fs->directory('b')->create();
        $fs->file('a/nested/file')->write('old'); $fs->file('a/branch/file')->write('branch');

        // A locked write protects every ancestor, not just its direct parent.
        whileWorker($root,'locked','a/nested/file','',function () use ($fs,$make): void {
            $other = $make();
            same('old',$other->file('a/nested/file')->read());
            fails(MutationBusyException::class,static fn()=>$other->directory('a')->deleteRecursively());
            fails(MutationBusyException::class,static fn()=>$other->directory('a/nested')->moveTo(new StoragePath('b/moved')));
            fails(MutationBusyException::class,static fn()=>$other->directory('a/nested')->copyTo(new StoragePath('b/copy')));
            fails(MutationBusyException::class,static fn()=>$other->file('a/nested/file')->delete());
            fails(MutationBusyException::class,static fn()=>$other->directory('a/new/deep')->create(true));
            $copy=$other->directory('a/branch')->copyTo(new StoragePath('b/copy'));
            same('branch',$copy->file('file')->read());
            $moved=$copy->moveTo(new StoragePath('b/moved'));same('branch',$moved->file('file')->read());$moved->deleteRecursively();
            $other->directory('b/new/deep')->create(true);same(true,$other->directory('b/new/deep')->exists());
            $other->directory('a/branch/new')->create();same(true,$other->directory('a/branch/new')->exists());
            $other->file('root-file')->write('root');same('root',$other->file('root-file')->read());
            $names=iterator_to_array($other->stagingNames('a/nested'),false);same(1,count($names));
            fails(MutationBusyException::class,static fn()=>$fs->recoverStaging('a/nested',$names[0]));
        },"written:11:1\n");
        same('new content',$fs->file('a/nested/file')->read());
        same([],iterator_to_array($fs->stagingNames('a/nested'),false));

        // A paused tree copy protects both source and destination subtrees, while
        // a sibling tree can be copied, renamed and removed concurrently.
        whileWorker($root,'copy','a/branch','b/copy',function () use ($fs): void {
            fails(MutationBusyException::class,static fn()=>$fs->file('a/branch/file')->write('conflict'));
            fails(MutationBusyException::class,static fn()=>$fs->directory('a/branch')->delete());
            fails(MutationBusyException::class,static fn()=>$fs->directory('b/copy')->create());
            fails(MutationBusyException::class,static fn()=>$fs->file('b/copy/file')->write('conflict'));
            fails(MutationBusyException::class,static fn()=>$fs->directory('b')->deleteRecursively());
            $other=$fs->directory('a/nested')->copyTo(new StoragePath('b/tree'));
            same('new content',$other->file('file')->read());
            $other=$other->moveTo(new StoragePath('b/moved'));$other->deleteRecursively();
            $fs->file('root-file')->write('independent');same('independent',$fs->file('root-file')->read());
            same(false,$fs->directory('b/copy')->exists());
        },"copied\n");
        same('branch',$fs->file('b/copy/file')->read());
        $fs->directory('b/copy')->deleteRecursively();

        // Prepared writes stage at the stable root, so a parent can move before
        // publication. Conditions refer to the current logical destination.
        whileWorker($root,'prepared','a/nested/file','replace',function () use ($fs): void {
            $names=iterator_to_array($fs->stagingNames(),false);same(1,count($names));
            same([],iterator_to_array($fs->stagingNames('a/nested'),false));
            $fs->directory('a/nested')->moveTo(new StoragePath('b/moved'));
            same('new content',$fs->file('b/moved/file')->read());
            fails(MutationBusyException::class,static fn()=>$fs->recoverStaging('',$names[0]));
        },"missing:11:1\n");
        same(false,$fs->directory('a/nested')->exists());same('new content',$fs->file('b/moved/file')->read());
        same([],iterator_to_array($fs->stagingNames(),false));
        $fs->directory('a/nested')->create();
        whileWorker($root,'prepared','a/nested/file','upsert',function () use ($fs): void {
            $fs->directory('a/nested')->deleteRecursively();$fs->directory('a/nested')->create();
        },"written:11:1\n");
        same('new content',$fs->file('a/nested/file')->read());
        whileWorker($root,'prepared','a/nested/new','create',function () use ($fs): void {
            $fs->file('a/nested/new')->writeWithMode('competitor',WriteMode::Create);
        },"exists:11:1\n");
        same('competitor',$fs->file('a/nested/new')->read());
        whileWorker($root,'prepared','a/nested/dir','upsert',function () use ($fs): void {
            $fs->directory('a/nested/dir')->create();
        },"wrong-kind:11:1\n");
        same(true,$fs->directory('a/nested/dir')->exists());
        $external=null;
        try {
            whileWorker($root,'prepared','a/nested/file','replace',function () use ($fs,$pool,&$external): void {
                $external=fopen($pool.'/'.LocalFileLocks::stripe(new StoragePath('a/nested/file')),'rb');
                same(true,flock($external,LOCK_EX|LOCK_NB));
            },"late-busy:11:1\n");
        } finally { if (is_resource($external)) fclose($external); }
        same('new content',$fs->file('a/nested/file')->read());same([],iterator_to_array($fs->stagingNames(),false));
        // Root-level Prepared is supported in this protocol; no root upgrade.
        whileWorker($root,'prepared','root-file','upsert',function () use ($fs): void {
            $fs->directory('b/new')->deleteRecursively();$fs->file('root-file')->write('changed');
            same('changed',$fs->file('root-file')->read());
        },"written:11:1\n");
        same('new content',$fs->file('root-file')->read());
        // A killed prepared worker leaves only a verified root staging orphan.
        $orphan=null;
        whileWorker($root,'prepared','a/nested/file','upsert',function () use ($fs,&$orphan): void {
            $names=iterator_to_array($fs->stagingNames(),false);same(1,count($names));$orphan=$names[0];
            fails(MutationBusyException::class,static fn()=>$fs->recoverStaging('',$orphan));
        },null);
        same(true,$fs->recoverStaging('',$orphan));same(false,$fs->recoverStaging('',$orphan));
        same('new content',$fs->file('a/nested/file')->read());
        same([],iterator_to_array($fs->stagingNames(),false));

        // SIGKILL also releases the locked writer's complete prefix set.
        $orphan=null;
        whileWorker($root,'locked','a/nested/file','',function () use ($fs,&$orphan): void {
            $names=iterator_to_array($fs->stagingNames('a/nested'),false);same(1,count($names));$orphan=$names[0];
            fails(MutationBusyException::class,static fn()=>$fs->directory('a/nested')->deleteRecursively());
        },null);
        same(true,$fs->recoverStaging('a/nested',$orphan));
        $fs->directory('a/nested')->moveTo(new StoragePath('b/tree'))->moveTo(new StoragePath('a/nested'));
        same('new content',$fs->file('a/nested/file')->read());

        // Same-path Create races in separate processes, including direct root files.
        foreach (['a/nested/race','race'] as $path) {
            $workers=[];
            try {
                foreach (['first','second'] as $value) {
                    $child=proc_open([PHP_BINARY,__DIR__.'/create-worker.php',$root,$value,$path,'hierarchical'],[['pipe','r'],['pipe','w'],['pipe','w']],$channels);
                    if(!is_resource($child))throw new RuntimeException('Cannot start create worker.');
                    $workers[]=[$child,$channels,$value];stream_set_timeout($channels[1],5);same("ready\n",fgets($channels[1]));
                }
                foreach($workers as [,$channels]){fwrite($channels[0],"go\n");fflush($channels[0]);}
                $outcomes=[];$winner=null;
                foreach($workers as [,$channels,$value]){$outcome=fgets($channels[1]);$outcomes[]=$outcome;if($outcome==="created\n")$winner=$value;}
                sort($outcomes,SORT_STRING);same(["created\n","exists\n"],$outcomes);same($winner,$fs->file($path)->read());
            }finally{foreach($workers as [$child,$channels]){foreach($channels as $pipe)fclose($pipe);if(proc_get_status($child)['running'])proc_terminate($child,9);proc_close($child);}}
            $fs->file($path)->delete();
        }
        // Missing stripe fails closed; neither initialization nor a writer replaces it.
        $slot=$pool.'/'.LocalFileLocks::stripe(new StoragePath('a/nested/file'));
        rename($slot,$slot.'.saved');
        try { fails(UnsafeEntryException::class,static fn()=>$make()->file('a/nested/file')->write('bad'));same(false,file_exists($slot)); }
        finally { rename($slot.'.saved',$slot); }
        $marker=$pool.'/protocol';$signature=file_get_contents($marker);file_put_contents($marker,'wrong');
        try{fails(UnsafeEntryException::class,static fn()=>$fs->file('a/nested/file')->write('bad'));fails(UnsafeEntryException::class,$make);}
        finally{file_put_contents($marker,$signature);}
        rename($pool,$pool.'.saved');
        try{fails(UnsafeEntryException::class,static fn()=>$fs->file('a/nested/file')->write('bad'));fails(InvalidOperationException::class,$make);same(false,is_dir($pool));}
        finally{rename($pool.'.saved',$pool);}
        $fs->file('a/nested/file')->write('released');same('released',$fs->file('a/nested/file')->read());
        removeTree($root);
    }
    printf("PASS hierarchy: %d checks (%d stream factory variants)\n",$checks,count($factories));
} finally { removeTree($base); }
