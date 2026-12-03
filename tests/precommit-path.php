<?php

declare(strict_types=1);

use Componenta\Filesystem\Exception\{DirectoryNotEmptyException, InvalidPathException};
use Componenta\Filesystem\Local\{FileMutationLockMode, FilePublicationMode, WritableLocalFilesystem};

require __DIR__.'/bootstrap.php';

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
    printf("PASS precommit path admission: %d checks\n",$checks);
}finally{removeTree($base);}
