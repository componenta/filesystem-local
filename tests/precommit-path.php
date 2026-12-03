<?php

declare(strict_types=1);

use Componenta\Filesystem\Exception\{DirectoryNotEmptyException, InvalidPathException};
use Componenta\Filesystem\StoragePath;
use Componenta\Filesystem\Local\{FileMutationLockMode, FilePublicationMode, WritableLocalFilesystem};

require __DIR__.'/bootstrap.php';
// Exercise the interpreter path as well as native I/O. Disable PCRE JIT
// before compiling any StoragePath regex, so a small backtracking limit can
// distinguish the empty root from a nonempty logical parent.
$originalJit=ini_get('pcre.jit');
ini_set('pcre.jit','0');

$base=sys_get_temp_dir().'/componenta-precommit-path-'.bin2hex(random_bytes(12));
mkdir($base,0700);
try{
    foreach($factories as $factory){
        foreach(FileMutationLockMode::cases() as $mode){
            $root=$base.'/case';mkdir($root,0700);
            try{
                $fs=new WritableLocalFilesystem($root,$factory,publicationMode:FilePublicationMode::Synced,fileMutationLockMode:$mode);
                $file=$fs->file('file');$file->write("data\0");
                $empty=$fs->directory('empty');$empty->create();
                $occupied=$fs->directory('occupied');$occupied->create();
                $occupied->file('child')->write('keep');
                // Retain already admitted handles; no fresh logical path
                // should be needed to decide whether the operation committed.
                $missing=$fs->directory('missing');
                $limit=ini_get('pcre.backtrack_limit');
                if($limit===false||ini_set('pcre.backtrack_limit','0')===false)throw new RuntimeException('Cannot configure PCRE failure probe.');
                $observed=[];
                try{
                    if(preg_match('//u','')!==1){
                        foreach([static fn()=>$file->delete(),static fn()=>$empty->delete(),
                            static fn()=>$occupied->delete(),static fn()=>$missing->delete()] as $operation){
                            try{$operation();$observed[]='success';}
                            catch(Throwable $e){$observed[]=$e::class;}
                        }
                    }
                }finally{ini_set('pcre.backtrack_limit',$limit);}
                if($observed!==[]){
                    same([InvalidPathException::class,InvalidPathException::class,DirectoryNotEmptyException::class,'success'],$observed,$mode->name);
                    same(true,$file->exists(),'Failed file delete must not commit.');
                    same("data\0",$file->read());
                    same(true,$empty->exists(),'Failed empty-directory delete must not commit.');
                    same('keep',$occupied->file('child')->read());
                    same(false,$missing->exists());
                    same([] ,iterator_to_array($fs->stagingNames(),false));
                    // A rejected attempt must release all mutation protection.
                    $file->delete();$empty->delete();$occupied->deleteRecursively();
                }else{echo "NOTE: reduced PCRE limit did not reject admission on this runtime.\n";}
            }finally{removeTree($root);}
        }
    }
    // With hierarchical locking the source parent is not otherwise
    // resolved as a StoragePath. Find a budget that admits the destination
    // root but rejects the nonempty source parent, without relying on a
    // version-specific PCRE step count.
    $root=$base.'/move';mkdir($root,0700);
    $fs=new WritableLocalFilesystem($root,$factories[0],publicationMode:FilePublicationMode::Synced,fileMutationLockMode:FileMutationLockMode::Hierarchical);
    $fs->directory('source')->create();
    $file=$fs->file('source/f');$file->write('data');
    $destination=new StoragePath('target');
    $limit=ini_get('pcre.backtrack_limit');$selected=null;$failure=null;
    try{
        foreach(['1','2','3','4','5','8'] as $candidate){
            if(ini_set('pcre.backtrack_limit',$candidate)===false)continue;
            try{new StoragePath();}catch(InvalidPathException){continue;}
            try{new StoragePath('source');}catch(InvalidPathException){$selected=$candidate;break;}
        }
        if($selected!==null){
            try{$file->moveTo($destination);$failure='success';}
            catch(Throwable $e){$failure=$e::class;}
        }
    }finally{if($limit!==false)ini_set('pcre.backtrack_limit',$limit);}
    if($selected!==null){
        same(InvalidPathException::class,$failure);
        same(true,$file->exists(),'Failed source parent admission must precede rename.');
        same('data',$file->read());
        same(false,$fs->file($destination)->exists());
        $file->moveTo($destination);
        same('data',$fs->file($destination)->read());
    }else{
        echo "NOTE: no asymmetric PCRE admission budget on this runtime.\n";
    }
    removeTree($root);
    printf("PASS precommit path admission: %d checks\n",$checks);
 }finally{if($originalJit!==false)ini_set('pcre.jit',$originalJit);removeTree($base);}
