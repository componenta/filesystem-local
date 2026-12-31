<?php

declare(strict_types=1);

namespace Componenta\Filesystem\Local {
    function stageContainer(string $path): bool { return LocalStaging::isName(basename($path)); }
    function stageMarker(string $path): bool { return basename($path)==='owner' && stageContainer(dirname($path)); }
    function stagePayload(string $path): bool { return basename($path)===LocalStaging::PAYLOAD && stageContainer(dirname($path)); }
    function stageFault(string $name): bool { return in_array($name,$GLOBALS['stageFaults']??[],true); }

    function mkdir(string $directory,int $permissions=0777,bool $recursive=false,$context=null): bool
    {
        if(stageContainer($directory)&&stageFault('container-mkdir'))return false;
        return $context===null?\mkdir($directory,$permissions,$recursive):\mkdir($directory,$permissions,$recursive,$context);
    }

    function chmod(string $filename,int $permissions): bool
    {
        if(stageFault('payload-chmod')&&stagePayload($filename))return false;
        if((stageContainer($filename)&&stageFault('container-chmod'))||(stageMarker($filename)&&stageFault('marker-chmod')))return false;
        return \chmod($filename,$permissions);
    }

    function fopen(string $filename,string $mode,bool $use_include_path=false,$context=null)
    {
        if(stageFault('payload-open')&&stagePayload($filename))return false;
        if(stageMarker($filename)&&stageFault('marker-open'))return false;
        $handle=$context===null?\fopen($filename,$mode,$use_include_path):\fopen($filename,$mode,$use_include_path,$context);
        if(stageMarker($filename)&&$mode==='xb')$GLOBALS['stageMarkerHandle']=$handle;
        return $handle;
    }

    function fwrite($stream,string $data,?int $length=null): int|false
    {
        if(stageMarker(stream_get_meta_data($stream)['uri'])&&stageFault('marker-short-write')){
            return \fwrite($stream,substr($data,0,-1));
        }
        return \fwrite($stream,$data,$length);
    }

    function fflush($stream): bool
    {
        if(stageFault('payload-flush')&&stagePayload(stream_get_meta_data($stream)['uri']))return false;
        if(stageMarker(stream_get_meta_data($stream)['uri'])&&stageFault('marker-flush'))return false;
        return \fflush($stream);
    }

    function fclose($stream): bool
    {
        $payload=stageFault('payload-close')&&stagePayload(stream_get_meta_data($stream)['uri']);
        $marker=stageMarker(stream_get_meta_data($stream)['uri']);
        $ok=\fclose($stream);
        if($payload)return false;
        if($marker&&stageFault('marker-close'))return false;
        return $ok;
    }

    function unlink(string $filename,$context=null): bool
    {
        if(stageMarker($filename)&&stageFault('marker-unlink'))return false;
        return $context===null?\unlink($filename):\unlink($filename,$context);
    }

    function rmdir(string $directory,$context=null): bool
    {
        if(stageContainer($directory)&&stageFault('container-rmdir'))return false;
        return $context===null?\rmdir($directory):\rmdir($directory,$context);
    }

    function scandir(string $directory,int $sorting_order=SCANDIR_SORT_ASCENDING,$context=null): array|false
    {
        if(stageContainer($directory)&&stageFault('container-list'))return false;
        return $context===null?\scandir($directory,$sorting_order):\scandir($directory,$sorting_order,$context);
    }
}

namespace {
    use Componenta\Filesystem\Exception\WriteException;
    use Componenta\Filesystem\Local\{LocalStaging,WritableLocalFilesystem};
    use Componenta\Filesystem\Local\Exception\{MutationCleanupException,PartialFileCreationException,UnsafeEntryException};

    require __DIR__.'/bootstrap.php';
    $root=sys_get_temp_dir().'/componenta-staging-failure-'.bin2hex(random_bytes(12));
    mkdir($root,0700);
    $stageFaults=[];$stageMarkerHandle=null;
    try {
        foreach($factories as $factory){
            $fs=new WritableLocalFilesystem($root,$factory);
            $file=$fs->file('target');
            $file->write('original');

            // Each preparation failure must leave the old target intact and
            // release all resources that were successfully acquired.
            foreach(['container-mkdir','container-chmod','marker-open','marker-chmod','marker-short-write','marker-flush','marker-close',
                'payload-open','payload-chmod','payload-flush','payload-close'] as $fault){
                $stageMarkerHandle=null;$stageFaults=[$fault];
                try{
                    fails(WriteException::class,static fn()=>$file->write('replacement'));
                }finally{$stageFaults=[];}
                same('original',$file->read(),$fault);
                same([],iterator_to_array($fs->stagingNames(),false),$fault);
                same(false,is_resource($stageMarkerHandle),$fault);
            }

            // Batch reporting uses the same staging lifecycle for constructor,
            // preparation and cleanup failures, without guessing by exception type.
            foreach(['container-mkdir','container-chmod','marker-open','marker-chmod','marker-short-write','marker-flush','marker-close'] as $fault){
                $stageFaults=[$fault];
                try {
                    $batch=fails(PartialFileCreationException::class,static fn()=>$fs->root->createFiles([['batch-failed','a'],['batch-later','b']]));
                } finally {$stageFaults=[];}
                same(0,$batch->completedFiles);same('batch-failed',$batch->failedPath->value);
                same(false,$batch->failedFilePublished);same(true,$batch->getPrevious() instanceof WriteException);
                same(false,$fs->file('batch-failed')->exists());same(false,$fs->file('batch-later')->exists());
                same([],iterator_to_array($fs->stagingNames(),false));same(false,is_resource($stageMarkerHandle));
            }
            $stageFaults=['marker-flush','marker-unlink'];
            try {
                $batch=fails(PartialFileCreationException::class,static fn()=>$fs->root->createFiles([['batch-failed','a'],['batch-later','b']]));
            } finally {$stageFaults=[];}
            same(false,$batch->failedFilePublished);same(0,$batch->completedFiles);
            same(true,$batch->getPrevious() instanceof MutationCleanupException);
            same(false,$fs->file('batch-failed')->exists());
            $names=iterator_to_array($fs->stagingNames(),false);same(1,count($names));
            same(true,$fs->recoverStaging('',$names[0]));
            $stageFaults=['container-list'];
            try {
                $batch=fails(PartialFileCreationException::class,static fn()=>$fs->root->createFiles([['batch-published','a'],['batch-later','b']]));
            } finally {$stageFaults=[];}
            same(true,$batch->failedFilePublished);same(0,$batch->completedFiles);
            same(true,$batch->getPrevious() instanceof MutationCleanupException);
            same('a',$fs->file('batch-published')->read());same(false,$fs->file('batch-later')->exists());
            $names=iterator_to_array($fs->stagingNames(),false);same(1,count($names));same(true,$fs->recoverStaging('',$names[0]));
            $fs->file('batch-published')->delete();

            // Both the primary operation and its cleanup fail. Retain the
            // complete cause chain and allow explicit recovery of valid remnants.
            $stageFaults=['marker-flush','marker-unlink'];
            try{
                $error=fails(MutationCleanupException::class,static fn()=>$file->write('replacement'));
            }finally{$stageFaults=[];}
            same(false,$error->committed);
            same(true,$error->operationFailure instanceof WriteException);
            same(true,$error->cleanupFailure instanceof WriteException);
            same('original',$file->read());
            same(false,is_resource($stageMarkerHandle));
            $names=iterator_to_array($fs->stagingNames(),false);same(1,count($names));
            same(LocalStaging::marker($names[0]),file_get_contents($root.'/'.$names[0].'/owner'));
            same(true,$fs->recoverStaging('',$names[0]));
            same([],iterator_to_array($fs->stagingNames(),false));

            // A container without a marker must never be treated as owned
            // staging; leave it for explicit inspection, not blind deletion.
            $stageFaults=['marker-open','container-rmdir'];
            try{$error=fails(MutationCleanupException::class,static fn()=>$file->write('replacement'));}
            finally{$stageFaults=[];}
            same(false,$error->committed);
            same('original',$file->read());
            $names=iterator_to_array($fs->stagingNames(),false);same(1,count($names));
            same(['.','..'],scandir($root.'/'.$names[0]));
            fails(UnsafeEntryException::class,static fn()=>$fs->recoverStaging('',$names[0]));
            same(true,is_dir($root.'/'.$names[0]));
            rmdir($root.'/'.$names[0]);

            // Publication succeeded, but removing the staging wrapper failed.
            // Report the committed state, preserve new data, and recover only
            // verified remnants; never report these failures as a rollback.
            foreach(['container-list','marker-unlink','container-rmdir'] as $fault){
                $file->write('original');$stageFaults=[$fault];
                try{$error=fails(MutationCleanupException::class,static fn()=>$file->write('replacement'));}
                finally{$stageFaults=[];}
                same(true,$error->committed,$fault);
                same(null,$error->operationFailure,$fault);
                same(true,$error->cleanupFailure instanceof WriteException,$fault);
                same('replacement',$file->read(),$fault);
                $names=iterator_to_array($fs->stagingNames(),false);same(1,count($names),$fault);
                $path=$root.'/'.$names[0];
                if($fault==='container-rmdir'){
                    same(['.','..'],scandir($path));
                    fails(UnsafeEntryException::class,static fn()=>$fs->recoverStaging('',$names[0]));
                    rmdir($path);
                }else{
                    same(LocalStaging::marker($names[0]),file_get_contents($path.'/owner'));
                    same(true,$fs->recoverStaging('',$names[0]));
                }
                same([],iterator_to_array($fs->stagingNames(),false));
            }
            $file->write('healthy');same('healthy',$file->read());
            $file->delete();
        }
        printf("PASS staging failure contracts: %d checks (%d stream factory variants)\n",$checks,count($factories));
    }finally{$stageFaults=[];removeTree($root);}
}
