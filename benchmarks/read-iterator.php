<?php

declare(strict_types=1);

use Componenta\Filesystem\{FileIterator,FileReadMode,FileReadSourceInterface};
use Componenta\Filesystem\Local\WritableLocalFilesystem;
use Componenta\Filesystem\Memory\MemoryFilesystem;

require dirname(__DIR__).'/tests/bootstrap.php';

/** The previous facade normalized keys, while the adapter enforced its own limits. */
function previousIterator(FileReadSourceInterface $source,FileReadMode $mode,int $size,int $maxBytes):Generator
{
    $parts=match($mode){
        FileReadMode::Lines=>$source->readLines($size,$maxBytes),
        FileReadMode::Chunks=>$source->readChunks($size,$maxBytes),
    };
    foreach($parts as $part)yield $part;
}

function verifyContent(iterable $parts,string $expected,int $count):void
{
    $hash=hash_init('sha256');$actualCount=0;$actualBytes=0;
    foreach($parts as $key=>$part){
        if($key!==$actualCount)throw new RuntimeException('Unexpected iterator key.');
        ++$actualCount;$actualBytes+=strlen($part);hash_update($hash,$part);
    }
    if($actualCount!==$count||$actualBytes!==strlen($expected)
        ||hash_final($hash)!==hash('sha256',$expected))throw new RuntimeException('Invalid iterator content.');
}

$repetitions=filter_var($argv[1]??'5',FILTER_VALIDATE_INT,['options'=>['min_range'=>3,'max_range'=>20]]);
if($repetitions===false)throw new InvalidArgumentException('Use 3 to 20 measured samples.');
$root=sys_get_temp_dir().'/componenta-read-iterator-bench-'.bin2hex(random_bytes(12));
if(!mkdir($root,0700))throw new RuntimeException('Cannot create benchmark root.');
$factory=$factories[count($factories)-1];
$totalBytes=4*1024*1024;
$rounds=4;
try{
    $storages=[
        'local'=>new WritableLocalFilesystem($root,$factory),
        'memory'=>new MemoryFilesystem($factory),
    ];
    $cases=[];
    foreach($storages as $backend=>$storage){
        foreach([[FileReadMode::Lines,64],[FileReadMode::Lines,1024],
            [FileReadMode::Chunks,4096],[FileReadMode::Chunks,65536]] as [$mode,$size]){
            $part=$mode===FileReadMode::Lines?str_repeat('x',$size-1)."\n":str_repeat("\0",$size);
            $count=intdiv($totalBytes,$size);
            $content=str_repeat($part,$count);
            $file=$storage->file($mode->name.'-'.$size);
            $file->write($content);
            $iterator=new FileIterator($file,$mode,$size,$size,$totalBytes);
            $factoriesForCase=[
                'previous'=>static fn()=>previousIterator($file,$mode,$size,$totalBytes),
                'current'=>static fn()=>$iterator->getIterator(),
            ];
            foreach($factoriesForCase as $variant=>$open){
                // Full content verification is outside timing, as are file
                // creation, configuration and source allocation.
                verifyContent($open(),$content,$count);
                $cases["$backend.$mode->name.$size.$variant"]=[
                    'operations'=>$count*$rounds,
                    'bytes'=>$totalBytes*$rounds,
                    'run'=>static function()use($open,$rounds,$count,$totalBytes):float{
                        $seen=0;$bytes=0;$keySum=0;
                        $start=hrtime(true);
                        for($r=0;$r<$rounds;++$r){
                            foreach($open() as $key=>$part){
                                ++$seen;$bytes+=strlen($part);$keySum+=$key;
                            }
                        }
                        $seconds=(hrtime(true)-$start)/1e9;
                        if($seen!==$count*$rounds||$bytes!==$totalBytes*$rounds
                            ||$keySum!==$rounds*intdiv($count*($count-1),2)||$seconds<=0){
                            throw new RuntimeException('Invalid measured iterator result.');
                        }
                        return $seconds;
                    },
                ];
            }
        }
    }

    $names=array_keys($cases);$samples=[];
    for($round=-1;$round<$repetitions;++$round){
        $offset=($round+1)%count($names);
        foreach(array_merge(array_slice($names,$offset),array_slice($names,0,$offset))as $name){
            $time=($cases[$name]['run'])();
            if($round>=0)$samples[$name][]=$time;
        }
    }
    $report=['php'=>PHP_VERSION,'os'=>PHP_OS_FAMILY,'machine'=>php_uname('m'),
        'factory'=>$factory::class,'tempDirectory'=>sys_get_temp_dir(),'samplesPerCase'=>$repetitions,
        'warmupsPerCase'=>1,'fileBytes'=>$totalBytes,'readsPerSample'=>$rounds,
        'xdebugMode'=>getenv('XDEBUG_MODE')?:null,'opcacheCli'=>ini_get('opcache.enable_cli'),
        'cases'=>[]];
    foreach($names as $name){
        $values=$samples[$name];sort($values,SORT_NUMERIC);$n=count($values);
        $median=$n%2?$values[intdiv($n,2)]:($values[$n/2-1]+$values[$n/2])/2;
        $report['cases'][$name]=['parts'=>$cases[$name]['operations'],'bytes'=>$cases[$name]['bytes'],
            'samplesSeconds'=>$values,'medianSeconds'=>$median,
            'partsPerSecond'=>$cases[$name]['operations']/$median,
            'MiBPerSecond'=>$cases[$name]['bytes']/$median/(1024*1024)];
        printf("READ ITERATOR BENCH %s: median %.3f ms; %.1f MiB/s\n",
            $name,1000*$median,$report['cases'][$name]['MiBPerSecond']);
    }
    $output=dirname(__DIR__).'/.coverage';
    if(!is_dir($output)&&!mkdir($output,0700))throw new RuntimeException('Cannot create benchmark report directory.');
    $json=json_encode($report,JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES)."\n";
    if(file_put_contents($output.'/read-iterator.json',$json)!==strlen($json))throw new RuntimeException('Cannot save benchmark report.');
}finally{removeTree($root);}
