<?php

declare(strict_types=1);

use Componenta\Filesystem\StoragePath;
use Componenta\Filesystem\Local\{LocalNamespace,PreviousLocalNamespace};

require dirname(__DIR__).'/tests/bootstrap.php';
require __DIR__.'/Fixtures/PreviousLocalNamespace.php';

$root=sys_get_temp_dir().'/componenta-namespace-bench-'.bin2hex(random_bytes(12));
if(!mkdir($root,0700))throw new RuntimeException('Cannot create private fixture.');
try{
    $previous=new PreviousLocalNamespace($root);
    $current=new LocalNamespace($root);
    $classes=['previous'=>$previous,'current'=>$current];
    $paths=[];$relative='';
    foreach(range(1,64) as $depth){
        $relative.=($relative===''?'':'/').'d';
        mkdir($root.'/'.$relative,0700);
        if(in_array($depth,[1,8,32,64],true)){
            file_put_contents($root.'/'.$relative.'/file','x');
            $paths[$depth]=new StoragePath($relative.'/file');
        }
    }
    mkdir($root.'/flat',0700);
    $entries=20000;
    for($i=0;$i<$entries;++$i)file_put_contents($root.'/flat/f-'.$i,'');
    $cases=[];
    foreach($paths as $depth=>$path){
        $expected=$previous->lookup($path);
        if($expected===null||$current->lookup($path)!==$expected)throw new RuntimeException('Fixture mismatch.');
        $iterations=max(100,intdiv(4000,$depth));
        $cases['lookup.depth'.$depth]=static function($ns)use($path,$iterations,$expected):void{
            for($i=0;$i<$iterations;++$i){
                $result=$ns->lookup($path);
                if($result===null||$result[0]!==$expected[0]||$result[1]['ino']!==$expected[1]['ino']||$result[1]['dev']!==$expected[1]['dev'])throw new RuntimeException('Lookup mismatch.');
            }
        };
        $cases['nativePath.depth'.$depth]=static function($ns)use($path,$expected):void{
            for($i=0;$i<10000;++$i)if($ns->nativePath($path)!==$expected[0])throw new RuntimeException('Path mismatch.');
        };
    }
    $expected=iterator_to_array($previous->names($root.'/flat'),false);
    if(count($expected)!==$entries||count(array_unique($expected))!==$entries)throw new RuntimeException('Invalid fixture listing.');
    $cases['native.names.20000']=static function($ns)use($root,$expected,$entries):void{
        $i=0;
        foreach($ns->names($root.'/flat') as $name){
            if($i>=$entries||$name!==$expected[$i])throw new RuntimeException('Listing order mismatch.');
            ++$i;
        }
        if($i!==$entries)throw new RuntimeException('Invalid listing count.');
    };
    $report=[];
    foreach($cases as $label=>$run){
        $samples=['previous'=>[],'current'=>[]];
        for($round=-1;$round<7;++$round){
            $variants=$round%2===0?$classes:array_reverse($classes,true);
            foreach($variants as $variant=>$ns){
                $start=hrtime(true);$run($ns);$elapsed=(hrtime(true)-$start)/1e9;
                if($round>=0)$samples[$variant][]=$elapsed;
            }
        }
        $medians=[];
        foreach($samples as $variant=>$times){sort($times,SORT_NUMERIC);$medians[$variant]=$times[3];}
        $report[$label]=['samplesSeconds'=>$samples,'medianSeconds'=>$medians];
        printf("NAMESPACE BENCH %s: previous %.3f ms; current %.3f ms; speedup %.3fx\n",$label,1000*$medians['previous'],1000*$medians['current'],$medians['previous']/$medians['current']);
    }
    $output=dirname(__DIR__).'/.coverage';
    if(!is_dir($output)&&!mkdir($output,0700))throw new RuntimeException('Cannot create report directory.');
    $json=json_encode(['php'=>PHP_VERSION,'samplesPerCase'=>7,'cases'=>$report],JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT)."\n";
    if(file_put_contents($output.'/namespace-benchmark.json',$json)!==strlen($json))throw new RuntimeException('Cannot save report.');
}finally{removeTree($root);}
