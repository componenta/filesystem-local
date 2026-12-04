<?php

declare(strict_types=1);

use Componenta\Filesystem\Local\{FileMutationLockMode,LocalFileLocks,LocalStaging,WritableLocalFilesystem};
use Componenta\Filesystem\Local\Exception\{MutationBusyException,UnsafeEntryException};
use Componenta\Filesystem\Exception\InvalidOperationException;

require __DIR__.'/bootstrap.php';

function poolInodes(string $path):array
{
    clearstatcache(true);
    $names=scandir($path);
    if($names===false)throw new RuntimeException('Cannot list published pool.');
    $result=[];
    foreach($names as $name){
        if($name==='.'||$name==='..')continue;
        $stat=lstat($path.'/'.$name);
        if($stat===false)throw new RuntimeException('Cannot inspect pool entry.');
        same(0100600,$stat['mode']&0177777);
        same(1,$stat['nlink']);
        if($name!=='protocol')same(0,$stat['size']);
        $result[$name]=[$stat['dev'],$stat['ino']];
    }
    same(257,count($result));
    return $result;
}

$base=sys_get_temp_dir().'/componenta-pool-crash-'.bin2hex(random_bytes(12));
mkdir($base,0700);$scenarios=0;
try{
    foreach($factories as $factory){
        foreach([FileMutationLockMode::Striped,FileMutationLockMode::Hierarchical] as $mode){
            foreach(['partial','before','after'] as $phase){
                ++$scenarios;
                $root=$base.'/case';mkdir($root,0700);
                try{
                    // A legacy maintenance handle can recover unpublished
                    // hierarchical remnants, but cannot mutate an activated root.
                    $maintenance=new WritableLocalFilesystem($root,$factory);
                    $poolName=$mode===FileMutationLockMode::Hierarchical?LocalFileLocks::HIERARCHICAL_NAME:LocalFileLocks::NAME;
                    $poolPath=$root.'/'.$poolName;
                    $worker=proc_open([PHP_BINARY,__DIR__.'/pool-recovery-worker.php',$root,$mode->name,$phase],
                        [['pipe','r'],['pipe','w'],['file',$base.'/worker.log','w']],$pipes);
                    if(!is_resource($worker))throw new RuntimeException('Cannot start pool provisioning worker.');
                    $killed=false;$before=null;$name=null;
                    try{
                        stream_set_timeout($pipes[1],10);
                        same("ready\n",fgets($pipes[1]),$mode->name.'/'.$phase);
                        $names=iterator_to_array($maintenance->stagingNames(),false);
                        same(1,count($names));$name=$names[0];
                        same(true,LocalStaging::isName($name));
                        $container=$root.'/'.$name;
                        same(LocalStaging::marker($name),file_get_contents($container.'/owner'));
                        same($phase==='after',is_dir($poolPath));
                        same($phase!=='after',is_dir($container.'/data'));
                        if($phase==='partial'){
                            $slots=scandir($container.'/data');
                            same(10,count($slots)); // eight slots and dot entries
                            same(false,is_file($container.'/data/protocol'));
                        }
                        if($phase==='before')$before=poolInodes($container.'/data');
                        if($phase==='after')$before=poolInodes($poolPath);
                        fails(MutationBusyException::class,static fn()=>$maintenance->recoverStaging('',$name));
                        same(true,is_dir($container));
                        same(true,proc_terminate($worker,9));$killed=true;
                    }finally{
                        if(!$killed)proc_terminate($worker,9);
                        foreach($pipes as $pipe)fclose($pipe);
                        proc_close($worker);
                    }
                    if($name===null)throw new RuntimeException('Missing staging name.');
                    if($phase==='after'){
                        if($mode===FileMutationLockMode::Hierarchical){
                            fails(UnsafeEntryException::class,static fn()=>$maintenance->recoverStaging('',$name));
                            fails(UnsafeEntryException::class,static fn()=>new WritableLocalFilesystem($root,$factory));
                        }
                        $storage=new WritableLocalFilesystem($root,$factory,fileMutationLockMode:$mode);
                        same(true,$storage->recoverStaging('',$name));
                        same($before,poolInodes($poolPath),'Recovery must not replace published lock inodes.');
                    }else{
                        if($mode===FileMutationLockMode::Hierarchical){
                            fails(InvalidOperationException::class,static fn()=>new WritableLocalFilesystem($root,$factory,fileMutationLockMode:$mode));
                        }
                        same(false,is_dir($poolPath));
                        same(true,$maintenance->recoverStaging('',$name));
                        same(['.','..'],scandir($root));
                        $storage=new WritableLocalFilesystem($root,$factory,fileMutationLockMode:$mode);
                    }
                    same(false,$storage->recoverStaging('',$name));
                    same([],iterator_to_array($storage->stagingNames(),false));
                    same([],paths($storage->root));
                    $stable=poolInodes($poolPath);
                    $storage->directory('work')->create();
                    $storage->file('work/data')->write("ok\0");
                    $storage->file('work/data')->append('!');
                    same("ok\0!",$storage->file('work/data')->read());
                    $storage->directory('work')->deleteRecursively();
                    same($stable,poolInodes($poolPath));
                    same([],iterator_to_array($storage->stagingNames(),false));
                }finally{removeTree($root);}
            }
        }
    }
    printf("PASS lock-pool crash recovery: %d scenarios, %d assertions\n",$scenarios,$checks);
}finally{removeTree($base);}
