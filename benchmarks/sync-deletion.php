<?php

declare(strict_types=1);

use Componenta\Filesystem\StoragePath;
use Componenta\Filesystem\Local\{FilePublicationMode, LocalNamespace, LocalTreeMutation, PreviousSyncLocalTreeMutation, TreeDeletionSyncMode};

require dirname(__DIR__).'/tests/bootstrap.php';
require __DIR__.'/Fixtures/PreviousSyncLocalTreeMutation.php';

function makeTree(string $root,string $shape):int{
    $tree=$root.'/tree';
    if(!mkdir($tree,0700))throw new RuntimeException('Cannot create fixture root.');
    $count=1;
    if($shape==='wide'){
        for($i=0;$i<5000;++$i){
            if(file_put_contents($tree.'/f-'.$i,'')!==0)throw new RuntimeException('Cannot create fixture file.');
            ++$count;
        }
    }else{
        for($i=0;$i<256;++$i){
            $directory=$tree.'/g-'.$i;
            if(!mkdir($directory,0700)||!mkdir($directory.'/nested',0700))throw new RuntimeException('Cannot create fixture directories.');
            $count+=2;
            for($j=0;$j<4;++$j){
                $parent=$j%2===0?$directory:$directory.'/nested';
                if(file_put_contents($parent.'/f-'.$j,'')!==0)throw new RuntimeException('Cannot create fixture file.');
                ++$count;
            }
        }
    }
    return $count;
}

function descriptors():int{
    $names=scandir('/proc/self/fd');
    if($names===false)throw new RuntimeException('Cannot count descriptors.');
    return count($names);
}

$root=sys_get_temp_dir().'/componenta-sync-delete-bench-'.bin2hex(random_bytes(12));
if(!mkdir($root,0700))throw new RuntimeException('Cannot create private fixture.');
try{
    $namespace=new LocalNamespace($root);
    $classes=['previous'=>PreviousSyncLocalTreeMutation::class,'current'=>LocalTreeMutation::class];
    $report=[];
    foreach(['wide','branched'] as $shape){
        foreach(TreeDeletionSyncMode::cases() as $policy){
            $samples=['previous'=>[],'current'=>[]];$peaks=$samples;
            for($round=-1;$round<5;++$round){
                $variants=$round%2===0?$classes:array_reverse($classes,true);
                foreach($variants as $variant=>$class){
                    $count=makeTree($root,$shape);
                    $path=new StoragePath('tree');
                    $mutation=new $class($namespace,FilePublicationMode::Synced,treeDeletionSyncMode:$policy);
                    // Both implementations require exactly the same exclusive
                    // root topology protection. Exclude lock setup from timing.
                    $locks=$namespace->lock();
                    $baselineFd=descriptors();
                    $failure=null;
                    try{
                        memory_reset_peak_usage();
                        $baseline=memory_get_usage();$start=hrtime(true);
                        $mutation->delete($path);
                        $elapsed=(hrtime(true)-$start)/1e9;
                        $peak=max(0,memory_get_peak_usage()-$baseline);
                        same($baselineFd,descriptors(),'Deletion leaks descriptors.');
                    }catch(Throwable $e){$failure=$e;throw $e;}
                    finally{LocalNamespace::releaseLocks($locks,$failure===null?true:null,$failure);}
                    clearstatcache(true);
                    same(false,is_dir($root.'/tree'),'Fixture must be fully deleted.');
                    same(['.','..'],scandir($root),'No residual files or staging.');
                    if($round>=0){$samples[$variant][]=$elapsed;$peaks[$variant][]=$peak;}
                }
            }
            $medians=[];
            foreach($samples as $variant=>$times){sort($times,SORT_NUMERIC);$medians[$variant]=$times[2];}
            $label=$shape.'.'.$policy->name;
            $report[$label]=['entries'=>$count,'medianSeconds'=>$medians,'samplesSeconds'=>$samples,'peakAdditionalPhpBytes'=>$peaks];
            printf("SYNC DELETE BENCH %s: previous %.3f ms; current %.3f ms; speedup %.3fx; peak bytes %d -> %d\n",
                $label,1000*$medians['previous'],1000*$medians['current'],$medians['previous']/$medians['current'],max($peaks['previous']),max($peaks['current']));
        }
    }
    $output=dirname(__DIR__).'/.coverage';
    if(!is_dir($output)&&!mkdir($output,0700))throw new RuntimeException('Cannot create report directory.');
    $json=json_encode(['php'=>PHP_VERSION,'samplesPerCase'=>5,'baselineCommit'=>'6bd59fd45b47704c346fc52385987bf5d79cd133','cases'=>$report],JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT)."\n";
    if(file_put_contents($output.'/sync-delete.json',$json)!==strlen($json))throw new RuntimeException('Cannot save report.');
}finally{removeTree($root);}
