<?php

declare(strict_types=1);

namespace Componenta\Filesystem\Local {
    // Trigger a real cooperating writer at a deterministic point in the
    // reader's native open. No metadata or inode identity is simulated.
    function fopen(string $filename,string $mode,bool $use_include_path=false,$context=null){
        if($filename!==($GLOBALS['racePath']??null)||$mode!=='rb'){
            return $context===null?\fopen($filename,$mode,$use_include_path):\fopen($filename,$mode,$use_include_path,$context);
        }
        $race=$GLOBALS['raceOpen']??null;
        $GLOBALS['raceOpen']=null;
        if($race==='before')($GLOBALS['racePublish'])();
        $handle=$context===null?\fopen($filename,$mode,$use_include_path):\fopen($filename,$mode,$use_include_path,$context);
        $GLOBALS['raceHandle']=$handle;
        if($race==='after')($GLOBALS['racePublish'])();
        return $handle;
    }
}

namespace {
    use Componenta\Filesystem\Local\{FileMutationLockMode, FilePublicationMode, WritableLocalFilesystem};
    use Componenta\Filesystem\Local\Exception\UnsafeEntryException;
    use Componenta\Filesystem\Local\Tests\NativeStream;

    require __DIR__.'/bootstrap.php';

    function versionBytes(int $version):string{
        return pack('N',$version).str_repeat(chr($version%251),65536+$version).pack('N',~$version);
    }
    function descriptorCount():int{
        $entries=scandir('/proc/self/fd');
        if($entries===false)throw new RuntimeException('Cannot count native descriptors.');
        return count($entries);
    }
    $base=sys_get_temp_dir().'/componenta-atomic-reader-'.bin2hex(random_bytes(12));
    mkdir($base,0700);
    $scenarios=0;
    try{
        foreach($factories as $factory){
            foreach(FileMutationLockMode::cases() as $mode){
                foreach(FilePublicationMode::cases() as $publication){
                    ++$scenarios;
                    $root=$base.'/case';mkdir($root,0700);
                    $worker=null;$pipes=[];$stopped=false;$retained=null;
                    try{
                        $fs=new WritableLocalFilesystem($root,$factory,publicationMode:$publication,fileMutationLockMode:$mode);
                        $fs->directory('work')->create();
                        $file=$fs->file('work/data');$file->write(versionBytes(0));
                        $racePath=$root.'/work/data';$raceOpen=null;$raceHandle=null;
                        $worker=proc_open([PHP_BINARY,__DIR__.'/atomic-reader-worker.php',$root,$mode->name,$publication->name],
                            [['pipe','r'],['pipe','w'],['file',$root.'/worker.log','w']],$pipes);
                        if(!is_resource($worker))throw new RuntimeException('Cannot start reader-race writer.');
                        stream_set_timeout($pipes[1],10);
                        same("ready\n",fgets($pipes[1]));
                        $publish=static function(int $version)use(&$pipes):void{
                            $command="write ".$version."\n";
                            same(strlen($command),fwrite($pipes[0],$command));
                            same(true,fflush($pipes[0]));
                            same("written ".$version."\n",fgets($pipes[1]),'Writer must publish the requested generation.');
                        };
                        $fdBaseline=descriptorCount();
                        $retained=$file->readStream();
                        same(substr(versionBytes(0),0,17),$retained->read(17));
                        $publish(1);
                        same(substr(versionBytes(0),17),$retained->getContents(),'An admitted old reader keeps its inode.');
                        $retained->close();$retained=null;
                        same(versionBytes(1),$file->read());
                        same($fdBaseline,descriptorCount(),'Completed reads release their descriptors.');

                        // First replace after pre-open path inspection, then
                        // replace after opening but before descriptor admission.
                        foreach(['before'=>2,'after'=>3] as $at=>$version){
                            $raceOpen=$at;$raceHandle=null;
                            $racePublish=static fn()=>$publish($version);
                            $error=fails(UnsafeEntryException::class,static fn()=>$file->readStream());
                            same('Native file identity changed during open.',$error->getMessage());
                            same(null,$raceOpen,'Race trigger must be consumed.');
                            same(false,is_resource($raceHandle),'Rejected native open must close its descriptor.');
                            same($fdBaseline,descriptorCount(),'Rejected reader must not leak a descriptor.');
                            same(versionBytes($version),$file->read(),'Fresh retry reads the whole new generation.');
                            same(0,NativeStream::$openCount);
                        }
                        $racePath=null;$raceHandle=null;$racePublish=null;
                        same([],iterator_to_array($fs->stagingNames('work'),false));
                        same(5,fwrite($pipes[0],"stop\n"));fflush($pipes[0]);
                        same("stopped\n",fgets($pipes[1]));
                        $stopped=true;
                    }finally{
                        $racePath=null;$raceOpen=null;$racePublish=null;$raceHandle=null;
                        if($retained!==null)$retained->close();
                        if(is_resource($worker)){
                            if(!$stopped)proc_terminate($worker,9);
                            foreach($pipes as $pipe)if(is_resource($pipe))fclose($pipe);
                            $exit=proc_close($worker);
                            if($stopped)same(0,$exit);
                        }
                        removeTree($root);
                    }
                }
            }
        }
        printf("PASS deterministic atomic reader races: %d scenarios, %d assertions\n",$scenarios,$checks);
    }finally{removeTree($base);}
}
