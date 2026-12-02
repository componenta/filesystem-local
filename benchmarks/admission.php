<?php

declare(strict_types=1);

use Componenta\Filesystem\StoragePath;
use Componenta\Filesystem\Local\LocalNamespace;

require dirname(__DIR__).'/tests/bootstrap.php';

$repetitions=filter_var($argv[1]??'5',FILTER_VALIDATE_INT,['options'=>['min_range'=>3,'max_range'=>20]]);
if($repetitions===false)throw new InvalidArgumentException('Use 3 to 20 measured samples.');
$root=sys_get_temp_dir().'/componenta-admission-bench-'.bin2hex(random_bytes(12));
if(!mkdir($root,0700))throw new RuntimeException('Cannot create benchmark root.');

try {
    $cases=[];
    // Use identical preconstructed paths and check the same expected result
    // for both implementations. The parent-allocation baseline is the exact
    // direct-child expression previously used by DirectoryIterator.
    foreach ([1,16,80] as $depth) {
        $prefix=str_repeat('d/', $depth-1);
        $parent=new StoragePath(rtrim($prefix,'/'));
        $other=new StoragePath($depth===1?'x':rtrim(substr($prefix,0,-2).'x/','/'));
        $pairs=[];
        for($i=0;$i<500;++$i) {
            $child=new StoragePath($prefix.'f-'.$i);
            $pairs[]=[$child,$i%2===0?$parent:$other];
        }
        foreach($pairs as $i=>[$child,$expectedParent]) {
            $expected=$i%2===0;
            if(($child->parent?->equals($expectedParent)??false)!==$expected
                ||$child->isDirectChildOf($expectedParent)!==$expected) {
                throw new RuntimeException('Benchmark relation fixture differs.');
            }
        }
        $rounds=30;
        foreach(['ParentAllocation','DirectChild'] as $method) {
            $cases['relation.'.$method.'.depth'.$depth]=[
                'operations'=>count($pairs)*$rounds,
                'expected'=>250*$rounds,
                'run'=>$method==='ParentAllocation'
                    ?static function()use($pairs,$rounds):int{
                        $hits=0;
                        for($r=0;$r<$rounds;++$r)foreach($pairs as [$child,$parent]) {
                            $hits+=(int)($child->parent?->equals($parent)??false);
                        }
                        return $hits;
                    }
                    :static function()use($pairs,$rounds):int{
                        $hits=0;
                        for($r=0;$r<$rounds;++$r)foreach($pairs as [$child,$parent]) {
                            $hits+=(int)$child->isDirectChildOf($parent);
                        }
                        return $hits;
                    },
            ];
        }
    }

    $entries=5000;
    for($i=0;$i<$entries;++$i) {
        if(file_put_contents($root.'/f-'.$i,'')!==0)throw new RuntimeException('Cannot create benchmark file.');
    }
    $namespace=new LocalNamespace($root);
    $missing='confirmed-missing';
    $scans=200;
    if($namespace->containsNativeName($root,$missing))throw new RuntimeException('Invalid negative fixture.');
    $cases['negativeScan.Generator']=[
        'operations'=>$scans,
        'expected'=>0,
        'run'=>static function()use($namespace,$root,$missing,$scans):int{
            $hits=0;
            for($i=0;$i<$scans;++$i)foreach($namespace->names($root) as $name) {
                if($name===$missing){++$hits;break;}
            }
            return $hits;
        },
    ];
    $cases['negativeScan.Direct']=[
        'operations'=>$scans,
        'expected'=>0,
        'run'=>static function()use($namespace,$root,$missing,$scans):int{
            $hits=0;
            for($i=0;$i<$scans;++$i)$hits+=(int)$namespace->containsNativeName($root,$missing);
            return $hits;
        },
    ];

    $names=array_keys($cases);$samples=[];
    for($round=-1;$round<$repetitions;++$round) {
        $offset=($round+1)%count($names);
        foreach(array_merge(array_slice($names,$offset),array_slice($names,0,$offset)) as $name) {
            $start=hrtime(true);
            $actual=($cases[$name]['run'])();
            $seconds=(hrtime(true)-$start)/1e9;
            if($actual!==$cases[$name]['expected']||$seconds<=0)throw new RuntimeException('Invalid measured workload: '.$name);
            if($round>=0)$samples[$name][]=$seconds;
        }
    }
    $report=[
        'php'=>PHP_VERSION,'os'=>PHP_OS_FAMILY,'machine'=>php_uname('m'),
        'samplesPerCase'=>$repetitions,'warmupsPerCase'=>1,'negativeDirectoryEntries'=>$entries,
        'xdebugMode'=>getenv('XDEBUG_MODE')?:null,'opcacheCli'=>ini_get('opcache.enable_cli'),
        'cases'=>[],
    ];
    foreach($names as $name) {
        $values=$samples[$name];sort($values,SORT_NUMERIC);$n=count($values);
        $median=$n%2?$values[intdiv($n,2)]:($values[$n/2-1]+$values[$n/2])/2;
        $report['cases'][$name]=[
            'operations'=>$cases[$name]['operations'],'samplesSeconds'=>$values,
            'medianSeconds'=>$median,'operationsPerSecond'=>$cases[$name]['operations']/$median,
        ];
        printf("ADMISSION BENCH %s: median %.3f ms; %.1f ops/s\n",$name,1000*$median,$cases[$name]['operations']/$median);
    }
    $output=dirname(__DIR__).'/.coverage';
    if(!is_dir($output)&&!mkdir($output,0700))throw new RuntimeException('Cannot create benchmark report directory.');
    $json=json_encode($report,JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES)."\n";
    if(file_put_contents($output.'/admission.json',$json)!==strlen($json))throw new RuntimeException('Cannot save benchmark report.');
}finally{removeTree($root);}
