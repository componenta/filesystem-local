<?php

declare(strict_types=1);

use Componenta\Filesystem\StoragePath;
use Componenta\Filesystem\Exception\EntryNotFoundException;
use Componenta\Filesystem\Local\{LocalMutation,LocalNamespace,PreviousBatchLocalMutation,FilePublicationMode,FileMutationLockMode,TreeDeletionSyncMode};

require dirname(__DIR__).'/tests/bootstrap.php';
require __DIR__.'/Fixtures/PreviousBatchLocalMutation.php';

$root=sys_get_temp_dir().'/componenta-batch-plan-bench-'.bin2hex(random_bytes(12));
if(!mkdir($root,0700))throw new RuntimeException('Cannot create private fixture.');
try{
    $namespace=new LocalNamespace($root);
    $implementations=['previous'=>PreviousBatchLocalMutation::class,'current'=>LocalMutation::class];
    $report=[];
    foreach(['prepare.100000'=>100000,'publish.1000'=>1000] as $label=>$count){
        $preparationOnly=$count===100000;
        $samples=['previous'=>[],'current'=>[]];$peaks=$samples;
        for($round=-1;$round<7;++$round){
            $variants=$round%2===0?$implementations:array_reverse($implementations,true);
            foreach($variants as $variant=>$class){
                $directory=new StoragePath('work');
                if(!$preparationOnly)mkdir($root.'/work',0700);
                $mutation=new $class($namespace,FilePublicationMode::Atomic,0,null,TreeDeletionSyncMode::PerEntry,FileMutationLockMode::PerDirectory);
                $input=(static function()use($count):Generator{
                    for($i=0;$i<$count;++$i)yield [(string)$i,pack('N',$i)];
                })();
                memory_reset_peak_usage();$baseline=memory_get_usage();$start=hrtime(true);
                $rejected=false;
                try{$mutation->createFiles($directory,$input,$count,4*$count);}
                catch(EntryNotFoundException $e){if(!$preparationOnly)throw $e;$rejected=true;}
                $elapsed=(hrtime(true)-$start)/1e9;
                $peak=max(0,memory_get_peak_usage()-$baseline);
                if($rejected!==$preparationOnly)throw new RuntimeException('Unexpected outcome.');
                if($preparationOnly){
                    if(iterator_to_array($namespace->names($root),false)!==[])throw new RuntimeException('Preparation published data.');
                }else{
                    $actual=iterator_to_array($namespace->names($root.'/work'),false);
                    if(count($actual)!==$count)throw new RuntimeException('Incorrect publication count.');
                    for($i=0;$i<$count;++$i)if(file_get_contents($root.'/work/'.$i)!==pack('N',$i))throw new RuntimeException('Content mismatch.');
                    removeTree($root.'/work');
                }
                unset($input,$mutation);
                if($round>=0){$samples[$variant][]=$elapsed;$peaks[$variant][]=$peak;}
            }
        }
        $medians=[];foreach($samples as $variant=>$times){sort($times,SORT_NUMERIC);$medians[$variant]=$times[3];}
        $report[$label]=['entries'=>$count,'samplesSeconds'=>$samples,'medianSeconds'=>$medians,'peakAdditionalPhpBytes'=>$peaks];
        printf("BATCH PLAN BENCH %s: previous %.3f ms; current %.3f ms; speedup %.3fx; peak bytes %d -> %d\n",$label,1000*$medians['previous'],1000*$medians['current'],$medians['previous']/$medians['current'],max($peaks['previous']),max($peaks['current']));
    }
    $output=dirname(__DIR__).'/.coverage';
    if(!is_dir($output)&&!mkdir($output,0700))throw new RuntimeException('Cannot create report directory.');
    $json=json_encode(['php'=>PHP_VERSION,'samplesPerCase'=>7,'cases'=>$report],JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT)."\n";
    if(file_put_contents($output.'/batch-plan.json',$json)!==strlen($json))throw new RuntimeException('Cannot save report.');
}finally{removeTree($root);}
