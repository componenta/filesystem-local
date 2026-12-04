<?php

declare(strict_types=1);

namespace Componenta\Filesystem\Local {
    function unlink(string $path): bool { return deleteModelNative($path, false); }
    function rmdir(string $path): bool { return deleteModelNative($path, true); }
    function deleteModelNative(string $path,bool $directory):bool
    {
        if(!($GLOBALS['deleteModelActive']??false))return $directory?\rmdir($path):\unlink($path);
        $relative=substr($path,strlen($GLOBALS['deleteModelRoot'])+1);
        $attempt=++$GLOBALS['deleteModelAttempts'];
        if($attempt===$GLOBALS['deleteModelFailAt']){
            $GLOBALS['deleteModelTrace'][]=['remove-failed',$relative];
            return false;
        }
        $ok=$directory?\rmdir($path):\unlink($path);
        if(!$ok)throw new \RuntimeException('Unexpected native delete failure: '.$relative);
        $GLOBALS['deleteModelTrace'][]=['removed',$relative];
        return true;
    }
    function fsync($handle):bool
    {
        if(!($GLOBALS['deleteModelActive']??false))return \fsync($handle);
        $native=stream_get_meta_data($handle)['uri'];
        $relative=$native===$GLOBALS['deleteModelRoot']?'':substr($native,strlen($GLOBALS['deleteModelRoot'])+1);
        $attempt=++$GLOBALS['deleteModelSyncs'];
        if($attempt===$GLOBALS['deleteModelSyncFailAt']){
            $GLOBALS['deleteModelTrace'][]=['sync-failed',$relative];
            return false;
        }
        $ok=\fsync($handle);
        if(!$ok)throw new \RuntimeException('Unexpected native sync failure: '.$relative);
        $GLOBALS['deleteModelTrace'][]=['synced',$relative];
        return true;
    }
}

namespace {
    use Componenta\Filesystem\Exception\WriteException;
    use Componenta\Filesystem\Local\{FileMutationLockMode,FilePublicationMode,TreeDeletionSyncMode,WritableLocalFilesystem};
    use Componenta\Filesystem\Local\Exception\{NamespaceSyncException,PartialDirectoryDeletionException,PublicationSyncException};

    require __DIR__.'/bootstrap.php';

    // Build the expected plan from a native listing before the operation.
    // No calls to adapter traversal, StoragePath::parent, or sync planning.
    function nativePlan(string $root):array {
        $paths=['tree'];
        for($i=0;$i<count($paths);++$i){
            $native=$root.'/'.$paths[$i];
            if(!is_dir($native))continue;
            $handle=\opendir($native);
            if($handle===false)throw new RuntimeException('Cannot enumerate model fixture.');
            try{
                while(($name=\readdir($handle))!==false){
                    if($name!=='.'&&$name!=='..')$paths[]=$paths[$i].'/'.$name;
                }
            }finally{\closedir($handle);}
        }
        return array_reverse($paths);
    }
    function parentName(string $name):string {
        $parent=dirname($name);
        return $parent==='.'?'':$parent;
    }
    function buildFixture(string $root):void {
        foreach(['tree','tree/0','tree/00','tree/é','tree/00/😀','tree/0/deep','tree/é/empty'] as $name){
            if(!mkdir($root.'/'.$name,0700))throw new RuntimeException('Cannot create model directory.');
        }
        foreach(['tree/f','tree/0/f','tree/00/f','tree/é/f','tree/00/😀/x','tree/00/😀/y','tree/0/deep/x'] as $name){
            if(file_put_contents($root.'/'.$name,$name."\0")!==strlen($name)+1)throw new RuntimeException('Cannot create model file.');
        }
    }

    // Independent event interpreter: group only actual reverse-BFS siblings.
    // Stop at the first requested failure and report exactly what committed.
    function expectedDeletion(array $plan,TreeDeletionSyncMode $policy,bool $synced,int $removeFailAt,int $syncFailAt):array {
        $trace=[];$removed=[];$syncCount=0;$attempt=0;$pending=null;
        $failure=null;$partialFailure=null;$failedPath=null;
        $flush=static function(string $parent,bool $complete)use(&$trace,&$removed,&$syncCount,$syncFailAt,&$failure,&$partialFailure):bool{
            if(++$syncCount===$syncFailAt){
                $trace[]=['sync-failed',$parent];
                $failure=['sync',$parent,count($removed),$complete,$partialFailure];
                return false;
            }
            $trace[]=['synced',$parent];return true;
        };
        foreach($plan as $path){
            $parent=parentName($path);
            if($pending!==null&&$pending!==$parent){
                if(!$flush($pending,false))break;
                $pending=null;
            }
            if(++$attempt===$removeFailAt){
                $trace[]=['remove-failed',$path];
                $failedPath=$path;$partialFailure=count($removed)>0?['partial',count($removed),$path]:['write'];
                if($pending!==null&&!$flush($pending,false))break;
                $failure=$partialFailure;break;
            }
            $trace[]=['removed',$path];$removed[]=$path;
            if($synced){
                if($policy===TreeDeletionSyncMode::PerEntry){
                    if(!$flush($parent,count($removed)===count($plan)))break;
                }else $pending=$parent;
            }
        }
        if($failure===null&&$pending!==null)$flush($pending,true);
        return [$trace,$removed,$failure];
    }

    function actualFailure(?Throwable $e):?array {
        if($e===null)return null;
        if($e instanceof NamespaceSyncException){
            same(true,$e->getPrevious() instanceof PublicationSyncException,'Native sync fault retains cause.');
            return ['sync',$e->directory->value,$e->changedEntries,$e->completed,actualFailure($e->operationFailure)];
        }
        if($e instanceof PartialDirectoryDeletionException){
            same(true,$e->getPrevious() instanceof WriteException,'Partial deletion retains cause.');
            return ['partial',$e->removedEntries,$e->failedPath->value];
        }
        if($e instanceof WriteException)return ['write'];
        return ['unexpected',$e::class,$e->getMessage()];
    }

    $base=sys_get_temp_dir().'/componenta-delete-model-'.bin2hex(random_bytes(12));
    mkdir($base,0700);$scenarios=0;$deleteModelActive=false;
    try{
        foreach($factories as $factory){
            foreach(FileMutationLockMode::cases() as $mode){
                $root=$base.'/case';mkdir($root,0700);
                try{
                    // Provision each lock pool on an empty root exactly once.
                    $atomic=new WritableLocalFilesystem($root,$factory,fileMutationLockMode:$mode);
                    foreach(TreeDeletionSyncMode::cases() as $policy){
                        $storage=new WritableLocalFilesystem($root,$factory,publicationMode:FilePublicationMode::Synced,fileMutationLockMode:$mode,treeDeletionSyncMode:$policy);
                        // Every native deletion, every synchronization, plus
                        // simultaneous partial-operation/flush failure.
                        $cases=[[0,0]];
                        for($i=1;$i<=14;++$i)$cases[]=[$i,0];
                        $syncLimit=$policy===TreeDeletionSyncMode::PerEntry?14:7;
                        for($i=1;$i<=$syncLimit;++$i)$cases[]=[0,$i];
                        if($policy===TreeDeletionSyncMode::PerParent)$cases[]=[2,1];
                        foreach($cases as [$removeFailAt,$syncFailAt]){
                            ++$scenarios;buildFixture($root);
                            $plan=nativePlan($root);same(14,count($plan));
                            [$expectedTrace,$removed,$expectedFailure]=expectedDeletion($plan,$policy,true,$removeFailAt,$syncFailAt);
                            $deleteModelRoot=$root;
                            $deleteModelAttempts=$deleteModelSyncs=0;
                            $deleteModelTrace=[];
                            $deleteModelFailAt=$removeFailAt;$deleteModelSyncFailAt=$syncFailAt;
                            $deleteModelActive=true;$failure=null;
                            try{$storage->directory('tree')->deleteRecursively();}
                            catch(Throwable $e){$failure=$e;}
                            finally{$deleteModelActive=false;}
                            $label=$mode->name.'/'.$policy->name.' remove='.$removeFailAt.' sync='.$syncFailAt;
                            same($expectedFailure,actualFailure($failure),$label.' outcome');
                            same($expectedTrace,$deleteModelTrace,$label.' event trace');
                            clearstatcache(true);
                            foreach($plan as $path){
                                same(!in_array($path,$removed,true),file_exists($root.'/'.$path),$label.' '.$path);
                                if(is_file($root.'/'.$path))same($path."\0",file_get_contents($root.'/'.$path));
                            }
                            // Locks must be released even after a combined failure.
                            $atomic->file('probe')->write('ok');$atomic->file('probe')->delete();
                            same([],iterator_to_array($storage->stagingNames(),false));
                            if(is_dir($root.'/tree'))removeTree($root.'/tree');
                        }
                    }
                }finally{removeTree($root);}
            }
        }
        printf("PASS branched deletion fault model: %d scenarios, %d assertions\n",$scenarios,$checks);
    }finally{$deleteModelActive=false;removeTree($base);}
}
