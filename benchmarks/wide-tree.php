<?php

declare(strict_types=1);

use Componenta\Filesystem\{DirectoryTraversalMode, DirectoryTraversalOrder};
use Componenta\Filesystem\Exception\TraversalLimitExceededException;
use Componenta\Filesystem\Local\LocalFilesystem;

require dirname(__DIR__).'/tests/bootstrap.php';

$count=filter_var($argv[1]??'100000',FILTER_VALIDATE_INT,['options'=>['min_range'=>1000,'max_range'=>200000]]);
$repetitions=filter_var($argv[2]??'3',FILTER_VALIDATE_INT,['options'=>['min_range'=>3,'max_range'=>10]]);
if($count===false||$repetitions===false)throw new InvalidArgumentException('Use 1000–200000 entries and 3–10 samples.');
$root=sys_get_temp_dir().'/componenta-wide-bench-'.bin2hex(random_bytes(12));
if(!mkdir($root,0700))throw new RuntimeException('Cannot create private fixture.');
$factory=$factories[0];

function fdCount():int
{
    $entries=scandir('/proc/self/fd');
    if($entries===false)throw new RuntimeException('Cannot inspect descriptors.');
    return count($entries);
}

function holdListings(LocalFilesystem $fs):array
{
    $holders=[];
    for($i=0;$i<16;++$i){
        $cursor=$fs->root->getIterator()->getIterator();
        $cursor->rewind();
        same(true,$cursor->valid(),'Native listing must be suspended.');
        $holders[]=$cursor;
    }
    return $holders;
}

/** Measure PHP peak above the live baseline, not total process RSS. */
function measure(callable $run):array
{
    $baselineFd=fdCount();
    memory_reset_peak_usage();
    $baselineMemory=memory_get_usage();
    $start=hrtime(true);
    $run();
    $elapsed=(hrtime(true)-$start)/1e9;
    $peak=max(0,memory_get_peak_usage()-$baselineMemory);
    same($baselineFd,fdCount(),'Descriptors must return to baseline.');
    if($elapsed<=0)throw new RuntimeException('Invalid elapsed time.');
    return ['seconds'=>$elapsed,'peakAdditionalPhpBytes'=>$peak];
}

try{
    mkdir($root.'/flat',0700);mkdir($root.'/small',0700);
    file_put_contents($root.'/small/one','x');
    for($i=0;$i<$count;++$i){
        $name=sprintf('f-%06d',$i);
        if(file_put_contents($root.'/flat/'.$name,'')!==0)throw new RuntimeException('Fixture creation failed.');
    }
    $fs=new LocalFilesystem($root,$factory);
    $flat=$fs->directory('flat');
    // Validate exact membership once, independently of timing and traversal order.
    $seen=array_fill(0,$count,false);
    foreach($flat as $entry){
        if(preg_match('/\Af-([0-9]{6})\z/D',$entry->name,$matches)!==1)throw new RuntimeException('Unexpected fixture entry.');
        $i=(int)$matches[1];
        if($i>=$count||$seen[$i])throw new RuntimeException('Duplicate or out-of-range entry.');
        $seen[$i]=true;
    }
    same(false,in_array(false,$seen,true),'Every fixture name must be present.');
    unset($seen,$entry,$matches);

    $expectedSum=intdiv($count*($count-1),2);
    $cases=[];
    foreach(DirectoryTraversalOrder::cases() as $order){
        $iterator=$flat->getIterator()->withMode(DirectoryTraversalMode::Recursive)->withOrder($order);
        $cases['traverse.'.$order->name]=static function()use($iterator,$count,$expectedSum):void{
            $observed=0;$sum=0;
            foreach($iterator as $entry){++$observed;$sum+=(int)substr($entry->name,2);}
            same($count,$observed);same($expectedSum,$sum);
        };
    }
    foreach([1,100] as $limit){
        $iterator=$flat->getIterator()->withLimit($limit);
        $cases['traverse.limit.'.$limit]=static function()use($iterator,$limit):void{
            $observed=0;foreach($iterator as $entry)++$observed;same($limit,$observed);
        };
    }
    foreach([true,false] as $exists){
        $cases['lookup.'.($exists?'present':'absent')]=static function()use($flat,$count,$exists):void{
            for($i=0;$i<10;++$i){
                $name=$exists?sprintf('f-%06d',intdiv($i*$count,10)):'missing-'.$i;
                same($exists,$flat->file($name)->exists());
            }
        };
    }

    // All sixteen live root listings share the adapter's descriptor budget.
    // The next traversal must take the overflow snapshot path. The exact
    // budget admits a snapshot, but not a second one until it is released.
    $exact=new LocalFilesystem($root,$factory,maxBufferedDirectoryNames:$count);
    $limited=new LocalFilesystem($root,$factory,maxBufferedDirectoryNames:$count-1);
    $holders=holdListings($limited);
    try{
        fails(TraversalLimitExceededException::class,static function()use($limited):void{
            foreach($limited->directory('flat')->getIterator()->withLimit(1) as $entry){}
        });
        same(['small/one'],paths($limited->directory('small')),'Failed large snapshot releases its reservation.');
    }finally{unset($holders);}

    $cases['snapshot.exact.limit.1']=static function()use($exact):void{
        $holders=holdListings($exact);
        try{
            $cursor=$exact->directory('flat')->getIterator()->withLimit(1)->getIterator();
            $cursor->rewind();same(true,$cursor->valid());
            fails(TraversalLimitExceededException::class,static fn()=>paths($exact->directory('small')));
            unset($cursor);
            same(['small/one'],paths($exact->directory('small')),'Abandoned snapshot releases its reservation.');
        }finally{unset($cursor,$holders);}
    };

    $baselineFd=fdCount();$samples=[];$names=array_keys($cases);
    for($round=-1;$round<$repetitions;++$round){
        $offset=($round+1)%count($names);
        foreach(array_merge(array_slice($names,$offset),array_slice($names,0,$offset)) as $name){
            $sample=measure($cases[$name]);
            same($baselineFd,fdCount());
            if($round>=0)$samples[$name][]=$sample;
        }
    }
    $report=['php'=>PHP_VERSION,'os'=>PHP_OS_FAMILY,'machine'=>php_uname('m'),
        'entries'=>$count,'samplesPerCase'=>$repetitions,'warmupsPerCase'=>1,
        'factory'=>$factory::class,'opcacheCli'=>ini_get('opcache.enable_cli'),
        'xdebugMode'=>getenv('XDEBUG_MODE')?:null,'cases'=>[]];
    foreach($names as $name){
        $seconds=array_column($samples[$name],'seconds');sort($seconds,SORT_NUMERIC);
        $n=count($seconds);$median=$n%2?$seconds[intdiv($n,2)]:($seconds[$n/2-1]+$seconds[$n/2])/2;
        $peak=max(array_column($samples[$name],'peakAdditionalPhpBytes'));
        $report['cases'][$name]=['samples'=>$samples[$name],'medianSeconds'=>$median,'maxAdditionalPhpBytes'=>$peak];
        printf("WIDE BENCH %s: median %.3f ms; peak additional PHP bytes %d\n",$name,1000*$median,$peak);
    }
    $output=dirname(__DIR__).'/.coverage';
    if(!is_dir($output)&&!mkdir($output,0700))throw new RuntimeException('Cannot create report directory.');
    $json=json_encode($report,JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES)."\n";
    if(file_put_contents($output.'/wide-tree.json',$json)!==strlen($json))throw new RuntimeException('Cannot save report.');
    printf("PASS wide-directory benchmark: %d entries, %d assertions, %d samples per case\n",$count,$checks,$repetitions);
}finally{removeTree($root);}
