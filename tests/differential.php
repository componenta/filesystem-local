<?php

declare(strict_types=1);

use Componenta\Filesystem\{DirectoryTraversalMode, FileInterface, FileReadMode, StoragePath, WriteMode};
use Componenta\Filesystem\Exception\{DirectoryNotEmptyException, EntryAlreadyExistsException, EntryNotFoundException, EntryTypeMismatchException, SizeLimitExceededException};
use Componenta\Filesystem\Local\{FileMutationLockMode, FilePublicationMode, WritableLocalFilesystem};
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
$stress=getenv('COMPONENTA_DIFFERENTIAL_STRESS')==='1';
$seeds=$stress?[601296,391729,81274,914327,527119]:[601296,391729];
$steps=$stress?200:140;
$operations=0;
try {
    foreach (FileMutationLockMode::cases() as $mode) {
        foreach (FilePublicationMode::cases() as $publication) {
            foreach ($seeds as $seed) {
                $native=$root.'/case';mkdir($native,0700);
                try {
                    // Stress also uses the installed PSR-17 factory for alternate seeds.
                    $factory=$factories[$seed%count($factories)];
                    $local=new WritableLocalFilesystem($native,$factory,publicationMode:$publication,fileMutationLockMode:$mode);
                    $memory=new MemoryFilesystem($factory);
                    // Independent, flat map oracle. The empty root is implicit.
                    $model=[];
                    mt_srand($seed);
                    for ($step=0;$step<$steps;++$step) {
                        ++$operations;
                        $directories=[''];$files=[];$nonRootDirs=[];
                        foreach ($model as $key=>$value) {
                            $path=substr($key,1);
                            if ($value===null) {$directories[]=$path;$nonRootDirs[]=$path;}
                            else $files[]=$path;
                        }
                        $parent=choose($directories);
                        // Keep generated depth and total tree size bounded.
                        if (substr_count($parent,'/')>=4) $parent='';
                        $name=choose(['0','1','n0','n1','n2','n3','n4','é','😀','.hidden']);
                        $path=joinPath($parent,$name);$key='/'.$path;
                        $occupied=array_key_exists($key,$model);$directory=$occupied&&$model[$key]===null;
                        $action=mt_rand(0,11);
                        if (count($model)>100&&$nonRootDirs!==[]) $action=4;
                        $expected=['ok',null];
                        if ($action===0) {
                            $operation=static fn($s)=>$s->directory($path)->create();
                            if ($occupied&&!$directory) $expected=['error',EntryTypeMismatchException::class];
                            else $model[$key]=null;
                        } elseif ($action===1||$action===2) {
                            $writeMode=choose(WriteMode::cases());$bytes=mt_rand(0,3)===0?'':pack('N',mt_rand())."\0\n";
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
                        } elseif ($action===8&&$files!==[]) {
                            // Binary chunk and line framing, including exact and exceeded
                            // budgets; collect completely to compare the portable outcome.
                            $source=choose($files);$content=$model['/'.$source];
                            $size=strlen($content);$part=mt_rand(1,8);
                            $limit=choose([null,0,$size,max(0,$size-1),$size+1]);
                            $chunks=mt_rand(0,1)===1;
                            $operation=static function($s)use($source,$part,$limit,$chunks){
                                $iterator=$s->file($source)->getIterator()->withMaxBytes($limit);
                                $iterator=$chunks
                                    ?$iterator->withMode(FileReadMode::Chunks)->withChunkSize($part)
                                    :$iterator->withMode(FileReadMode::Lines)->withMaxLineBytes($part);
                                return iterator_to_array($iterator,false);
                            };
                            $parts=$content===''?[]:($chunks?str_split($content,$part):preg_split('/(?<=\n)/',$content,-1,PREG_SPLIT_NO_EMPTY));
                            $overLine=!$chunks&&array_filter($parts,static fn(string $line):bool=>strlen($line)>$part)!==[];
                            $expected=($limit!==null&&$size>$limit)||$overLine
                                ?['error',SizeLimitExceededException::class]:['ok',$parts];
                        } elseif ($action===9) {
                            // One failure dimension at a time: adapters may check a
                            // condition before or after consuming the caller's stream.
                            $bytes=mt_rand(0,3)===0?'':pack('N',mt_rand())."\0\n";
                            $limit=choose([null,strlen($bytes),max(0,strlen($bytes)-1)]);
                            $writeMode=choose(WriteMode::cases());
                            if (($occupied&&$writeMode===WriteMode::Create)||$directory||(!$occupied&&$writeMode===WriteMode::Replace)) $limit=null;
                            $operation=static function($s)use($path,$bytes,$limit,$writeMode,$factory){
                                $input=$factory->createStream('prefix'.$bytes);$input->seek(6);
                                try { $s->file($path)->writeStreamWithMode($input,$writeMode,$limit); }
                                finally {
                                    if (!$input->isReadable()) throw new RuntimeException('Adapter closed caller-owned stream.');
                                    $input->close();
                                }
                            };
                            if ($occupied&&$writeMode===WriteMode::Create) $expected=['error',EntryAlreadyExistsException::class];
                            elseif ($directory) $expected=['error',EntryTypeMismatchException::class];
                            elseif (!$occupied&&$writeMode===WriteMode::Replace) $expected=['error',EntryNotFoundException::class];
                            elseif ($limit!==null&&strlen($bytes)>$limit) $expected=['error',SizeLimitExceededException::class];
                            else $model[$key]=$bytes;
                        } elseif ($action===10&&$files!==[]) {
                            $source=choose($files);
                            $operation=static fn($s)=>$s->file($source)->copyTo(new StoragePath($source));
                            $expected=['error',\\Componenta\\Filesystem\\Exception\\InvalidOperationException::class];
                        } elseif ($action===11) {
                            $operation=static fn($s)=>$s->directory($path)->createExclusive();
                            if ($occupied) $expected=['error',EntryAlreadyExistsException::class];
                            else $model[$key]=null;
                        } else {
                            $operation=static fn($s)=>$s->file($path)->delete();
                            if ($directory) $expected=['error',EntryTypeMismatchException::class];
                            else unset($model[$key]);
                        }
                        $label=$mode->name.'/'.$publication->name.' seed '.$seed.' step '.$step.' action '.$action.' '.$path;
                        same($expected,outcome($operation,$memory),$label.' Memory');
                        same($expected,outcome($operation,$local),$label.' Local');
                        ksort($model,SORT_STRING);
                        same($model,treeSnapshot($memory),$label.' Memory namespace');
                        same($model,treeSnapshot($local),$label.' Local namespace');
                    }
                } finally { removeTree($native); }
            }
        }
    }
    printf("PASS model-based adapter differential: %d operations, %d checks (%s profile)\n",$operations,$checks,$stress?'stress':'regular');
} finally { removeTree($root); }
