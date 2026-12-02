<?php

declare(strict_types=1);

use Componenta\Filesystem\{DirectoryTraversalMode, FileInterface, StoragePath, WriteMode};
use Componenta\Filesystem\Exception\{DirectoryNotEmptyException, EntryAlreadyExistsException, EntryNotFoundException, EntryTypeMismatchException};
use Componenta\Filesystem\Local\{FileMutationLockMode, WritableLocalFilesystem};
use Componenta\Filesystem\Memory\MemoryFilesystem;

require __DIR__.'/bootstrap.php';

function treeSnapshot($storage): array
{
    $state=[];
    foreach ($storage->root->getIterator()->withMode(DirectoryTraversalMode::Recursive) as $entry) {
        $state['/'.$entry->path->value]=$entry instanceof FileInterface?$entry->read():null;
    }
    ksort($state,SORT_STRING);
    return $state;
}
function outcome(callable $operation,$storage): array
{
    try { return ['ok',$operation($storage)]; }
    catch (Throwable $e) { return ['error',$e::class]; }
}
function choose(array $values): mixed { return $values[mt_rand(0,count($values)-1)]; }
function descendants(array $model,string $path): array
{
    return array_filter($model,static fn(string $key):bool=>$key==='/'.$path||str_starts_with($key,'/'.$path.'/'),ARRAY_FILTER_USE_KEY);
}
function joinPath(string $parent,string $name): string {return $parent===''?$name:$parent.'/'.$name;}

$root=sys_get_temp_dir().'/componenta-differential-'.bin2hex(random_bytes(12));
mkdir($root,0700);
try {
    foreach (FileMutationLockMode::cases() as $mode) {
        $native=$root.'/case';mkdir($native,0700);
        try {
            $factory=$factories[0];
            $local=new WritableLocalFilesystem($native,$factory,fileMutationLockMode:$mode);
            $memory=new MemoryFilesystem($factory);
            // Independent, flat map oracle. The empty root is implicit.
            $model=[];
            mt_srand(601296);
            for ($step=0;$step<140;++$step) {
                $directories=[''];$files=[];$nonRootDirs=[];
                foreach ($model as $key=>$value) {
                    $path=substr($key,1);
                    if ($value===null) {$directories[]=$path;$nonRootDirs[]=$path;}
                    else $files[]=$path;
                }
                $parent=choose($directories);
                // Keep generated depth and total tree size bounded.
                if (substr_count($parent,'/')>=4) $parent='';
                $name='n'.mt_rand(0,8);
                $path=joinPath($parent,$name);$key='/'.$path;
                $occupied=array_key_exists($key,$model);$directory=$occupied&&$model[$key]===null;
                $action=mt_rand(0,7);
                if (count($model)>100&&$nonRootDirs!==[]) $action=4;
                $expected=['ok',null];
                if ($action===0) {
                    $operation=static fn($s)=>$s->directory($path)->create();
                    if ($occupied&&!$directory) $expected=['error',EntryTypeMismatchException::class];
                    else $model[$key]=null;
                } elseif ($action===1||$action===2) {
                    $writeMode=choose(WriteMode::cases());$bytes=pack('N',mt_rand())."\0\n";
                    $operation=static fn($s)=>$s->file($path)->writeWithMode($bytes,$writeMode);
                    if ($occupied&&$writeMode===WriteMode::Create) $expected=['error',EntryAlreadyExistsException::class];
                    elseif ($directory) $expected=['error',EntryTypeMismatchException::class];
                    elseif (!$occupied&&$writeMode===WriteMode::Replace) $expected=['error',EntryNotFoundException::class];
                    else $model[$key]=$bytes;
                } elseif ($action===3) {
                    $bytes=pack('n',mt_rand(0,65535));
                    $operation=static fn($s)=>$s->file($path)->append($bytes);
                    if ($directory) $expected=['error',EntryTypeMismatchException::class];
                    else $model[$key]=($model[$key]??'').$bytes;
                } elseif ($action===4&&$nonRootDirs!==[]) {
                    $path=choose($nonRootDirs);$subtree=descendants($model,$path);$recursive=mt_rand(0,1)===1;
                    $operation=$recursive?static fn($s)=>$s->directory($path)->deleteRecursively():static fn($s)=>$s->directory($path)->delete();
                    if (!$recursive&&count($subtree)>1) $expected=['error',DirectoryNotEmptyException::class];
                    else foreach ($subtree as $child=>$_) unset($model[$child]);
                } elseif ($action===5&&$files!==[]) {
                    $source=choose($files);$target=joinPath($parent,'m'.$step);$move=mt_rand(0,1)===1;
                    $operation=$move
                        ?static fn($s)=>$s->file($source)->moveTo(new StoragePath($target))->path->value
                        :static fn($s)=>$s->file($source)->copyTo(new StoragePath($target))->path->value;
                    $expected=['ok',$target];$model['/'.$target]=$model['/'.$source];
                    if ($move) unset($model['/'.$source]);
                } elseif ($action===6&&$nonRootDirs!==[]) {
                    $source=choose($nonRootDirs);$target='tree-'.$step;$subtree=descendants($model,$source);
                    $move=count($subtree)>20||mt_rand(0,1)===1;
                    $operation=$move
                        ?static fn($s)=>$s->directory($source)->moveTo(new StoragePath($target))->path->value
                        :static fn($s)=>$s->directory($source)->copyTo(new StoragePath($target))->path->value;
                    $expected=['ok',$target];
                    foreach ($subtree as $child=>$value) $model['/'.$target.substr($child,strlen('/'.$source))]=$value;
                    if ($move) foreach ($subtree as $child=>$_) unset($model[$child]);
                } elseif ($action===7&&$files!==[]) {
                    $source=choose($files);$offset=mt_rand(0,10);$length=mt_rand(0,8);
                    $operation=static fn($s)=>$s->file($source)->readRange($offset,$length);
                    $expected=['ok',substr($model['/'.$source],$offset,$length)];
                } else {
                    $operation=static fn($s)=>$s->file($path)->delete();
                    if ($directory) $expected=['error',EntryTypeMismatchException::class];
                    else unset($model[$key]);
                }
                $label=$mode->name.' step '.$step.' action '.$action.' '.$path;
                same($expected,outcome($operation,$memory),$label.' Memory');
                same($expected,outcome($operation,$local),$label.' Local');
                ksort($model,SORT_STRING);
                same($model,treeSnapshot($memory),$label.' Memory namespace');
                same($model,treeSnapshot($local),$label.' Local namespace');
            }
        } finally { removeTree($native); }
    }
    printf("PASS model-based adapter differential: %d checks\n",$checks);
} finally { removeTree($root); }
