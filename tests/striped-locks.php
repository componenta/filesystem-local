<?php

declare(strict_types=1);

use Componenta\Filesystem\Local\{FileMutationLockMode, LocalFileLocks, WritableLocalFilesystem};
use Componenta\Filesystem\Local\Exception\{MutationBusyException, UnsafeEntryException};
use Componenta\Filesystem\Exception\InvalidPathException;
use Componenta\Filesystem\StoragePath;

require __DIR__.'/bootstrap.php';
if (!function_exists('proc_open')) throw new RuntimeException('Striped lock tests require proc_open.');
$base = sys_get_temp_dir().'/componenta-stripes-'.bin2hex(random_bytes(12)); mkdir($base, 0700);
try {
    foreach ($factories as $factory) {
        $root = $base.'/root'; mkdir($root, 0700);
        $legacy = new WritableLocalFilesystem($root, $factory);
        $legacy->directory('a/nested')->create(true); $legacy->directory('b')->create();
        $legacy->file('a/held')->write('old');
        $fs = new WritableLocalFilesystem($root, $factory, fileMutationLockMode: FileMutationLockMode::Striped);
        same(FileMutationLockMode::Striped, $fs->fileMutationLockMode);
        same(FileMutationLockMode::PerDirectory, $legacy->fileMutationLockMode);
        $lockDir = $root.'/'.LocalFileLocks::NAME;
        same(true, is_dir($lockDir)); same(259,count(scandir($lockDir))); // 256 slots, marker, dot entries
        same([], iterator_to_array($fs->stagingNames(), false));
        same(['a','b'], paths($fs->root));
        fails(InvalidPathException::class, static fn() => $fs->directory(LocalFileLocks::NAME)->exists());
        fails(UnsafeEntryException::class, static fn() => $fs->recoverStaging('', LocalFileLocks::NAME));
        clearstatcache(true); $slotInode = stat($lockDir.'/'.LocalFileLocks::stripe(new StoragePath('a/held')))['ino'];
        $held = LocalFileLocks::stripe(new StoragePath('a/held'));
        $others = []; $collision = null;
        for ($i=0; $i<10000 && ($collision===null || count($others)<4); ++$i) {
            $candidate = 'a/p'.$i;
            $stripe = LocalFileLocks::stripe(new StoragePath($candidate));
            if ($stripe === $held) $collision ??= $candidate;
            else $others[$stripe] = $candidate;
        }
        if ($collision===null || count($others)<4) throw new RuntimeException('Cannot find test stripe paths.');
        $others = array_values($others);
        $p = proc_open([PHP_BINARY,__DIR__.'/parallel-worker.php',$root,'a/held','striped'],[['pipe','r'],['pipe','w'],['pipe','w']],$pipes);
        if (!is_resource($p)) throw new RuntimeException('Cannot start striped writer.');
        $completed = false;
        try {
            stream_set_timeout($pipes[1],5); same("ready\n",fgets($pipes[1]));
            same('old',$fs->file('a/held')->read());
            // A second instance can reuse the provisioned pool while another writer runs.
            $other = new WritableLocalFilesystem($root,$factory,fileMutationLockMode:FileMutationLockMode::Striped);
            $other->file($others[0])->write('parallel'); same('parallel',$other->file($others[0])->read());
            $other->file($others[0])->copyTo(new StoragePath($others[1])); same('parallel',$other->file($others[1])->read());
            $other->file($others[1])->moveTo(new StoragePath($others[2])); same(false,$other->file($others[1])->exists());
            $other->file($others[2])->delete(); same(false,$other->file($others[2])->exists());
            fails(MutationBusyException::class,static fn()=>$other->file('a/held')->write('conflict'));
            fails(MutationBusyException::class,static fn()=>$other->file('a/held')->delete());
            fails(MutationBusyException::class,static fn()=>$other->file('a/held')->copyTo(new StoragePath($others[3])));
            fails(MutationBusyException::class,static fn()=>$other->file($collision)->write('collision'));
            same(false,$other->file($collision)->exists());
            // Legacy parent-exclusive writers and the root topology barrier still conflict.
            fails(MutationBusyException::class,static fn()=>$legacy->file('a/other')->write('legacy'));
            fails(MutationBusyException::class,static fn()=>$other->directory('a')->deleteRecursively());
            fails(MutationBusyException::class,static fn()=>$other->file('root-file')->write('root'));
            $staging=iterator_to_array($other->stagingNames('a'),false); same(1,count($staging));
            fails(MutationBusyException::class,static fn()=>$other->recoverStaging('a',$staging[0]));
            $input=$factory->createStream('blocked');
            try {
                fails(MutationBusyException::class,static fn()=>$other->file('a/held')->writeStream($input)); same(0,$input->tell());
            } finally {$input->close();}
            fwrite($pipes[0],"go\n");fflush($pipes[0]);same("written\n",fgets($pipes[1]));$completed=true;
        } finally {
            foreach($pipes as $pipe)fclose($pipe);if(!$completed)proc_terminate($p,9);$exit=proc_close($p);if($completed)same(0,$exit);
        }
        same('new content',$fs->file('a/held')->read());
        $legacy->file('a/legacy')->write('legacy');same('legacy',$fs->file('a/legacy')->read());
        // Same-stripe transfer must not lock one native descriptor twice.
        $fs->file('a/held')->copyTo(new StoragePath($collision));
        same('new content',$fs->file($collision)->read());
        $fs->file($collision)->delete();
        // Check the opposite direction of legacy interoperability.
        $p=proc_open([PHP_BINARY,__DIR__.'/parallel-worker.php',$root,'a/held'],[['pipe','r'],['pipe','w'],['pipe','w']],$pipes);
        if(!is_resource($p))throw new RuntimeException('Cannot start legacy writer.');
        $completed=false;
        try {
            stream_set_timeout($pipes[1],5);same("ready\n",fgets($pipes[1]));
            fails(MutationBusyException::class,static fn()=>$fs->file($others[0])->write('blocked'));
            fwrite($pipes[0],"go\n");fflush($pipes[0]);same("written\n",fgets($pipes[1]));$completed=true;
        }finally{foreach($pipes as $pipe)fclose($pipe);if(!$completed)proc_terminate($p,9);$exit=proc_close($p);if($completed)same(0,$exit);}
        // Process death must release stripe and parent locks, but leave pool inodes stable.
        $p=proc_open([PHP_BINARY,__DIR__.'/parallel-worker.php',$root,'a/held','striped'],[['pipe','r'],['pipe','w'],['pipe','w']],$pipes);
        if(!is_resource($p))throw new RuntimeException('Cannot start crash writer.');
        try {
            stream_set_timeout($pipes[1],5);same("ready\n",fgets($pipes[1]));
            $orphans=iterator_to_array($fs->stagingNames('a'),false);same(1,count($orphans));
            fails(MutationBusyException::class,static fn()=>$fs->recoverStaging('a',$orphans[0]));
            same(true,proc_terminate($p,9));
        }finally{proc_terminate($p,9);foreach($pipes as $pipe)fclose($pipe);proc_close($p);}
        same(true,$fs->recoverStaging('a',$orphans[0]));same('new content',$fs->file('a/held')->read());
        clearstatcache(true);same($slotInode,stat($lockDir.'/'.$held)['ino']);
        // Missing or malformed lock files are never silently recreated.
        $slot = $lockDir.'/'.$held; rename($slot,$slot.'.saved');
        try {fails(UnsafeEntryException::class,static fn()=>$fs->file('a/held')->write('bad'));same(false,file_exists($slot));}
        finally {rename($slot.'.saved',$slot);}
        link($slot,$slot.'.linked');try{fails(UnsafeEntryException::class,static fn()=>$fs->file('a/held')->write('bad'));}finally{unlink($slot.'.linked');}
        file_put_contents($slot,'unexpected');try{fails(UnsafeEntryException::class,static fn()=>$fs->file('a/held')->write('bad'));}finally{file_put_contents($slot,'');}
        chmod($slot,0644);try{fails(UnsafeEntryException::class,static fn()=>$fs->file('a/held')->write('bad'));}finally{chmod($slot,0600);}
        rename($slot,$slot.'.saved');symlink($slot.'.saved',$slot);
        try {fails(UnsafeEntryException::class,static fn()=>$fs->file('a/held')->write('bad'));}finally{unlink($slot);rename($slot.'.saved',$slot);}
        $marker=$lockDir.'/protocol';$signature=file_get_contents($marker);file_put_contents($marker,'wrong');
        try {fails(UnsafeEntryException::class,static fn()=>$fs->file('a/held')->write('bad'));}
        finally {file_put_contents($marker,$signature);}
        same('new content',$fs->file('a/held')->read());
        $fs->file('a/held')->write('ok');same('ok',$fs->file('a/held')->read());
        // Exclusive creation remains correct for two striped workers and for mixed modes.
        foreach (['striped','legacy'] as $secondMode) {
            $workers=[];
            try {
                foreach ([['first','striped'],['second',$secondMode]] as [$value,$mode]) {
                    $child=proc_open([PHP_BINARY,__DIR__.'/create-worker.php',$root,$value,'a/race',$mode],[['pipe','r'],['pipe','w'],['pipe','w']],$channels);
                    if(!is_resource($child))throw new RuntimeException('Cannot start create worker.');
                    $workers[]=[$child,$channels,$value];stream_set_timeout($channels[1],5);same("ready\n",fgets($channels[1]));
                }
                foreach($workers as [,$channels]){fwrite($channels[0],"go\n");fflush($channels[0]);}
                $outcomes=[];$winner=null;
                foreach($workers as [,$channels,$value]){$outcome=fgets($channels[1]);$outcomes[]=$outcome;if($outcome==="created\n")$winner=$value;}
                sort($outcomes,SORT_STRING);same(["created\n","exists\n"],$outcomes);same($winner,$fs->file('a/race')->read());
            }finally{foreach($workers as [$child,$channels]){foreach($channels as $pipe)fclose($pipe);if(proc_get_status($child)['running'])proc_terminate($child,9);proc_close($child);}}
            $fs->file('a/race')->delete();
        }
        // A preexisting unrecognized infrastructure directory is not adopted.
        $bad=$base.'/bad';mkdir($bad,0700);mkdir($bad.'/'.LocalFileLocks::NAME,0700);
        fails(UnsafeEntryException::class,static fn()=>new WritableLocalFilesystem($bad,$factory,fileMutationLockMode:FileMutationLockMode::Striped));
        removeTree($bad);removeTree($root);
    }
    printf("PASS striped file mutations: %d checks (%d stream factory variants)\n",$checks,count($factories));
} finally { removeTree($base); }
