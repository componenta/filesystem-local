<?php

declare(strict_types=1);

use Componenta\Filesystem\{FileIterator,FileReadMode,StoragePath};
use Componenta\Filesystem\Local\{LocalFile,LocalFilesystem,LocalNamespace,PreviousReadLocalFile};

require dirname(__DIR__).'/tests/bootstrap.php';
require __DIR__.'/Fixtures/PreviousReadLocalFile.php';

$root=sys_get_temp_dir().'/componenta-source-bench-'.bin2hex(random_bytes(12));
if(!mkdir($root,0700))throw new RuntimeException('Cannot create private fixture.');
try{
    $report=[];
    $size=4*1024*1024;$rounds=4;
    foreach($factories as $factory){
        $storage=new LocalFilesystem($root,$factory);
        $namespace=new LocalNamespace($root);
        foreach([[FileReadMode::Lines,64],[FileReadMode::Lines,1024],[FileReadMode::Chunks,4096],[FileReadMode::Chunks,65536]] as [$mode,$partSize]){
            $part=$mode===FileReadMode::Lines?str_repeat('x',$partSize-1)."\n":str_repeat("\0",$partSize);
            $count=intdiv($size,$partSize);
            $content=str_repeat($part,$count);
            $path=new StoragePath('data');
            if(file_put_contents($root.'/data',$content)!==$size)throw new RuntimeException('Cannot create fixture.');
            $sources=[
                'previous'=>new PreviousReadLocalFile($storage,$namespace,$path,$factory),
                'current'=>new LocalFile($storage,$namespace,$path,$factory),
            ];
            $iterators=[];
            foreach($sources as $variant=>$source){
                $iterator=new FileIterator($source,$mode,$partSize,$partSize,$size);
                $hash=hash_init('sha256');$seen=0;
                foreach($iterator as $key=>$bytes){
                    if($key!==$seen||$bytes!==$part)throw new RuntimeException('Unexpected part or key.');
                    ++$seen;hash_update($hash,$bytes);
                }
                if($seen!==$count||hash_final($hash)!==hash('sha256',$content))throw new RuntimeException('Content mismatch.');
                $iterators[$variant]=$iterator;
            }
            $samples=['previous'=>[],'current'=>[]];
            for($round=-1;$round<7;++$round){
                $variants=$round%2===0?$iterators:array_reverse($iterators,true);
                foreach($variants as $variant=>$iterator){
                    $seen=0;$bytes=0;$keySum=0;
                    $start=hrtime(true);
                    for($i=0;$i<$rounds;++$i){
                        foreach($iterator as $key=>$part){++$seen;$bytes+=strlen($part);$keySum+=$key;}
                    }
                    $elapsed=(hrtime(true)-$start)/1e9;
                    if($seen!==$count*$rounds||$bytes!==$size*$rounds||$keySum!==$rounds*intdiv($count*($count-1),2))throw new RuntimeException('Incorrect measured result.');
                    if($round>=0)$samples[$variant][]=$elapsed;
                }
            }
            $medians=[];foreach($samples as $variant=>$times){sort($times,SORT_NUMERIC);$medians[$variant]=$times[3];}
            $label=$factory::class.'.'.$mode->name.'.'.$partSize;
            $report[$label]=['bytes'=>$size*$rounds,'parts'=>$count*$rounds,'samplesSeconds'=>$samples,'medianSeconds'=>$medians];
            printf("LOCAL SOURCE BENCH %s: previous %.3f ms; current %.3f ms; speedup %.3fx\n",$label,1000*$medians['previous'],1000*$medians['current'],$medians['previous']/$medians['current']);
        }
    }
    $output=dirname(__DIR__).'/.coverage';
    if(!is_dir($output)&&!mkdir($output,0700))throw new RuntimeException('Cannot create report directory.');
    $json=json_encode(['php'=>PHP_VERSION,'samplesPerCase'=>7,'cases'=>$report],JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT)."\n";
    if(file_put_contents($output.'/local-source-benchmark.json',$json)!==strlen($json))throw new RuntimeException('Cannot save report.');
}finally{removeTree($root);}
