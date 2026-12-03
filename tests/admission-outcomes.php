<?php

declare(strict_types=1);

use Componenta\Filesystem\Exception\InvalidOperationException;
use Componenta\Filesystem\{StoragePath, WriteMode};
use Componenta\Filesystem\Local\{
    AppendMode, FileMutationLockMode, FilePublicationMode, LocalFileLocks,
    LocalMutation, LocalNamespace, LocalStaging, TreeDeletionSyncMode,
    WritableLocalFilesystem
};

require __DIR__.'/bootstrap.php';

/**
 * Compare observable success or exception type explicitly. A native warning
 * promoted to ErrorException is a different outcome, not a valid rejection.
 * Return only scalars/null from the probe, avoiding object-graph diagnostics.
 */
function checkOutcome(string $label,array $expected,callable $probe): void
{
    try {
        $actual=['ok',$probe()];
    } catch (Throwable $failure) {
        $actual=['error',$failure::class];
        $label.='; observed: '.$failure->getMessage();
    }
    same($expected,$actual,$label);
}

$base=sys_get_temp_dir().'/componenta-admission-outcomes-'.bin2hex(random_bytes(12));
mkdir($base,0700);
try {
    foreach ($factories as $index=>$factory) {
        $root=$base.'/root-'.$index;
        mkdir($root,0700);
        $namespace=new LocalNamespace($root);
        $device=lstat($root)['dev'];
        foreach ([false,true] as $hierarchical) {
            checkOutcome('Uninitialized pool has no entry',['ok',null],
                static fn()=>LocalFileLocks::inspect($namespace,$root,$device,$hierarchical));
        }

        $mutation=new LocalMutation(
            $namespace,FilePublicationMode::Atomic,0,null,
            TreeDeletionSyncMode::PerEntry,FileMutationLockMode::PerDirectory,
        );
        $consumed=false;
        $chunks=(static function()use(&$consumed):Generator{
            $consumed=true;
            yield 'unexpected';
        })();
        checkOutcome('Prepared root rejects before input is consumed',['error',InvalidOperationException::class],
            static fn()=>$mutation->writePrepared(new StoragePath(),$chunks,WriteMode::Upsert));
        same(false,$consumed);
        same(['.','..'],scandir($root));

        $storage=new WritableLocalFilesystem($root,$factory);
        $file=$storage->file('append');
        checkOutcome('Missing file accepts empty in-place append',['ok',null],
            static fn()=>$file->append('',AppendMode::InPlace));
        same(true,$file->exists());same('',$file->read());
        checkOutcome('Existing file accepts in-place append',['ok',null],
            static fn()=>$file->append("a\0",AppendMode::InPlace));
        same("a\0",$file->read());

        $staging=LocalStaging::pathFor($root.'/target');
        LocalStaging::create($staging);
        $name=basename($staging);
        checkOutcome('Marker-only recovery completes with an empty plan',['ok',true],
            static fn()=>$storage->recoverStaging('',$name));
        same(false,is_dir($staging));
        same(false,$storage->recoverStaging('',$name));
        same("a\0",$file->read());

        $striped=new WritableLocalFilesystem($root,$factory,fileMutationLockMode:FileMutationLockMode::Striped);
        checkOutcome('Published pool is discoverable',['ok',$root.'/'.LocalFileLocks::NAME],
            static function()use($namespace,$root,$device):?string{
                $pool=LocalFileLocks::inspect($namespace,$root,$device);
                return $pool===null?null:$pool[0];
            });
        same("a\0",$striped->file('append')->read());
        removeTree($root);
    }
    printf("PASS explicit admission outcomes: %d checks (%d stream factory variants)\n",$checks,count($factories));
} finally { removeTree($base); }
