<?php

declare(strict_types=1);

use Componenta\Filesystem\{StoragePath};
use Componenta\Filesystem\Local\{AppendMode,FileMutationLockMode,LocalFileLocks,StreamWriteMode,WritableLocalFilesystem};
use Componenta\Filesystem\Memory\MemoryFilesystem;

require dirname(__DIR__).'/tests/bootstrap.php';
require __DIR__.'/workload-data.php';

$repetitions=filter_var($argv[1]??'5',FILTER_VALIDATE_INT,['options'=>['min_range'=>3,'max_range'=>20]]);
if($repetitions===false)throw new InvalidArgumentException('Use 3 to 20 measured samples.');
$base=sys_get_temp_dir().'/componenta-workload-bench-'.bin2hex(random_bytes(12));
if(!mkdir($base,0700))throw new RuntimeException('Cannot create benchmark root.');
$factory=$factories[0];
$serialOps=500;
$serialData=str_repeat("\xA5",4096);
$appendOps=32;
$appendBase=str_repeat("\0",4*1024*1024);
$appendData=str_repeat("\x5A",1024);
$workers=4;$workerOps=8;$delay=2000;

/** Time only the workload, not setup or content validation. */
function elapsed(callable $work):float
{
    $start=hrtime(true);$work();
    $seconds=(hrtime(true)-$start)/1e9;
    if($seconds<=0)throw new RuntimeException('Invalid benchmark duration.');
    return $seconds;
}

/** Find distinct leaf stripes, none equal to their common parent stripe. */
function workerPaths(int $count):array
{
    $paths=[];$used=[LocalFileLocks::stripe(new StoragePath('work'))=>true];
    for($i=0;count($paths)<$count;++$i){
        $path='work/file-'.$i;$slot=LocalFileLocks::stripe(new StoragePath($path));
        if(isset($used[$slot]))continue;
        $used[$slot]=true;$paths[]=$path;
    }
    return $paths;
}

/** Return wall-clock duration between releasing the barrier and all completions. */
function parallelWrites(string $root,FileMutationLockMode $mode,StreamWriteMode $streamMode,array $paths,int $rounds,int $delay):float
{
    $children=[];$completed=false;
    try{
        foreach($paths as $worker=>$path){
            $process=proc_open(
                [PHP_BINARY,'-d','opcache.enable_cli=0',__DIR__.'/workload-worker.php',$root,$mode->name,$streamMode->name,$path,(string)$worker,(string)$rounds,(string)$delay],
                [['pipe','r'],['pipe','w'],['pipe','w']],$pipes
            );
            if(!is_resource($process))throw new RuntimeException('Cannot start benchmark worker.');
            $children[]=[$process,$pipes];
            stream_set_timeout($pipes[1],20);
            if(fgets($pipes[1])!=="ready\n")throw new RuntimeException('Benchmark worker did not become ready.');
        }
        $seconds=elapsed(static function()use($children):void{
            foreach($children as [,$pipes]){
                if(fwrite($pipes[0],"go\n")!==3||!fflush($pipes[0]))throw new RuntimeException('Cannot release benchmark barrier.');
            }
            foreach($children as [,$pipes]){
                if(fgets($pipes[1])!=="done\n")throw new RuntimeException('Benchmark worker did not complete.');
            }
        });
        $completed=true;
        return $seconds;
    }finally{
        $failed=false;
        foreach($children as [$process,$pipes]){
            if(!$completed)proc_terminate($process,9);
            foreach($pipes as $pipe)fclose($pipe);
            $status=proc_close($process);
            if($completed&&$status!==0)$failed=true;
        }
        if($failed)throw new RuntimeException('Benchmark worker exited unsuccessfully.');
    }
}

$cases=[];
$cases['serial.memory.4KiB']=['operations'=>$serialOps,'run'=>static function(string $root)use($factory,$serialOps,$serialData):float{
    $fs=new MemoryFilesystem($factory);$fs->directory('work')->create();
    $file=$fs->file('work/file');
    $file->write($serialData);
    $time=elapsed(static function()use($file,$serialOps,$serialData):void{
        for($i=0;$i<$serialOps;++$i)$file->write($serialData);
    });
    if($file->read()!==$serialData)throw new RuntimeException('Invalid Memory result.');
    return $time;
}];
foreach(FileMutationLockMode::cases()as $mode){
    $cases['serial.local.'.$mode->name.'.4KiB']=['operations'=>$serialOps,'run'=>static function(string $root)use($factory,$serialOps,$serialData,$mode):float{
        $fs=new WritableLocalFilesystem($root,$factory,fileMutationLockMode:$mode);
        $fs->directory('work')->create();
        $file=$fs->file('work/file');$file->write($serialData);
        $time=elapsed(static function()use($file,$serialOps,$serialData):void{
            for($i=0;$i<$serialOps;++$i)$file->write($serialData);
        });
        if($file->read()!==$serialData||iterator_to_array($fs->stagingNames('work'),false)!==[])throw new RuntimeException('Invalid Local result.');
        return $time;
    }];
}
foreach(AppendMode::cases()as $mode){
    $cases['append.local.'.$mode->name]=['operations'=>$appendOps,'run'=>static function(string $root)use($factory,$appendBase,$appendData,$appendOps,$mode):float{
        $fs=new WritableLocalFilesystem($root,$factory);
        $file=$fs->file('file');$file->write($appendBase);
        $expected=hash('sha256',$appendBase.str_repeat($appendData,$appendOps));
        $time=elapsed(static function()use($file,$appendOps,$appendData,$mode):void{
            for($i=0;$i<$appendOps;++$i)$file->append($appendData,$mode);
        });
        if(hash_file('sha256',$root.'/file')!==$expected||iterator_to_array($fs->stagingNames(),false)!==[])throw new RuntimeException('Invalid append result.');
        return $time;
    }];
}
// Distinct names expose the negative-lookup scaling hidden by repeated upserts.
foreach ([500,2000] as $entryCount) {
    foreach (['Individual','Batch'] as $strategy) {
        $cases['create.local.'.$strategy.'.'.$entryCount]=[
            'operations'=>$entryCount,
            'run'=>static function(string $root)use($factory,$entryCount,$strategy):float{
                $fs=new WritableLocalFilesystem($root,$factory);
                $dir=$fs->directory('work');$dir->create();
                $files=[];
                for($i=0;$i<$entryCount;++$i)$files[]=['f-'.$i,pack('N',$i)];
                $time=elapsed(static function()use($dir,$files,$strategy,$entryCount):void{
                    if($strategy==='Batch') {
                        $dir->createFiles($files,maxEntries:$entryCount,maxBytes:4*$entryCount);
                    } else {
                        foreach($files as [$name,$bytes])$dir->file($name)->writeWithMode($bytes,\Componenta\Filesystem\WriteMode::Create);
                    }
                });
                foreach($files as [$name,$bytes])if($dir->file($name)->read()!==$bytes)throw new RuntimeException('Invalid mass creation content.');
                if(count(paths($dir))!==$entryCount||iterator_to_array($fs->stagingNames('work'),false)!==[])throw new RuntimeException('Invalid mass creation namespace.');
                return $time;
            },
        ];
    }
}
foreach (['Wide','Deep'] as $shape) {
    $entryCount=$shape==='Wide'?2000:80;
    $cases['traverse.local.'.$shape]=[
        'operations'=>$entryCount,
        'run'=>static function(string $root)use($factory,$entryCount,$shape):float{
            $fs=new WritableLocalFilesystem($root,$factory);
            $path=$root;
            for($i=0;$i<$entryCount;++$i) {
                if($shape==='Wide')file_put_contents($root.'/f-'.$i,'x');
                else { $path.='/d';mkdir($path,0700); }
            }
            $count=0;
            $time=elapsed(static function()use($fs,&$count):void{
                foreach($fs->root->getIterator()->withMode(\Componenta\Filesystem\DirectoryTraversalMode::Recursive) as $entry)++$count;
            });
            if($count!==$entryCount)throw new RuntimeException('Invalid traversal count.');
            return $time;
        },
    ];
}
$cases['read.local.Range64']=['operations'=>1000,'run'=>static function(string $root)use($factory):float{
    $fs=new WritableLocalFilesystem($root,$factory);
    $bytes=str_repeat('0123456789abcdef',262144);
    $file=$fs->file('data');$file->write($bytes);
    $result='';
    $time=elapsed(static function()use($file,&$result,$bytes):void{
        for($i=0;$i<1000;++$i)$result.=$file->readRange(($i*7919)%(strlen($bytes)-64),64);
    });
    $expected='';for($i=0;$i<1000;++$i)$expected.=substr($bytes,($i*7919)%(strlen($bytes)-64),64);
    if($result!==$expected)throw new RuntimeException('Invalid range read content.');
    return $time;
}];
$paths=workerPaths($workers);
foreach([
    [FileMutationLockMode::PerDirectory,StreamWriteMode::Locked],
    [FileMutationLockMode::PerDirectory,StreamWriteMode::Prepared],
    [FileMutationLockMode::Striped,StreamWriteMode::Locked],
    [FileMutationLockMode::Hierarchical,StreamWriteMode::Locked],
]as [$mode,$streamMode]){
    $cases['parallel.local.'.$mode->name.'.'.$streamMode->name]=['operations'=>$workers*$workerOps,'run'=>static function(string $root)use($factory,$paths,$workerOps,$delay,$mode,$streamMode):float{
        $fs=new WritableLocalFilesystem($root,$factory,fileMutationLockMode:$mode);
        $fs->directory('work')->create();
        $time=parallelWrites($root,$mode,$streamMode,$paths,$workerOps,$delay);
        foreach($paths as $worker=>$path){
            if($fs->file($path)->read()!==workloadPayload($worker,$workerOps-1))throw new RuntimeException('Invalid concurrent write result.');
        }
        if(iterator_to_array($fs->stagingNames(),false)!==[]||iterator_to_array($fs->stagingNames('work'),false)!==[])throw new RuntimeException('Unexpected staging after benchmark.');
        return $time;
    }];
}
$names=array_keys($cases);$samples=[];
try{
    // One excluded warmup for every case, then rotate order across samples.
    // Setup, provisioning, cleanup and digest validation are outside timing.
    for($round=-1;$round<$repetitions;++$round){
        $offset=($round+1)%count($names);
        $order=array_merge(array_slice($names,$offset),array_slice($names,0,$offset));
        foreach($order as $name){
            $root=$base.'/sample';if(!mkdir($root,0700))throw new RuntimeException('Cannot create sample root.');
            try{$time=($cases[$name]['run'])($root);}
            finally{removeTree($root);}
            if($round>=0)$samples[$name][]=$time;
        }
    }
    $report=[
        'php'=>PHP_VERSION,'os'=>PHP_OS_FAMILY,'machine'=>php_uname('m'),
        'factory'=>$factory::class,'tempDirectory'=>sys_get_temp_dir(),
        'samplesPerCase'=>$repetitions,'warmupsPerCase'=>1,
        'serialBytes'=>strlen($serialData),'appendInitialBytes'=>strlen($appendBase),'appendBytes'=>strlen($appendData),
        'workers'=>$workers,'workerOperations'=>$workerOps,'streamBytes'=>262144,'delayPerReadUs'=>$delay,
        'publicationMode'=>'Atomic','xdebugMode'=>getenv('XDEBUG_MODE')?:null,'opcacheCli'=>ini_get('opcache.enable_cli'),
        'cases'=>[],
    ];
    foreach($names as $name){
        $values=$samples[$name];sort($values,SORT_NUMERIC);$n=count($values);
        $median=$n%2?$values[intdiv($n,2)]:($values[$n/2-1]+$values[$n/2])/2;
        $operations=$cases[$name]['operations'];
        $report['cases'][$name]=[
            'operations'=>$operations,'samplesSeconds'=>$values,'medianSeconds'=>$median,
            'operationsPerSecond'=>$operations/$median,
        ];
        printf("BENCH %s: median %.3f ms; %.1f ops/s; min %.3f ms; max %.3f ms\n",$name,1000*$median,$operations/$median,1000*$values[0],1000*$values[$n-1]);
    }
    $output=dirname(__DIR__).'/.coverage';
    if(!is_dir($output)&&!mkdir($output,0700))throw new RuntimeException('Cannot create benchmark report directory.');
    $json=json_encode($report,JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES)."\n";
    if(file_put_contents($output.'/workloads.json',$json)!==strlen($json))throw new RuntimeException('Cannot save benchmark report.');
    printf("BENCH environment: PHP %s, %s, %d measured samples, %d workers, %d us artificial read delay\n",PHP_VERSION,php_uname('m'),$repetitions,$workers,$delay);
}finally{removeTree($base);}
