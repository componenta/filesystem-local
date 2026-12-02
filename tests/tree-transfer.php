<?php

declare(strict_types=1);

namespace Componenta\Filesystem\Local {
    function rename(string $from,string $to): bool
    {
        return $to === ($GLOBALS['importRenameFail'] ?? null) ? false : \rename($from,$to);
    }
    function fsync($handle): bool
    {
        if(isset($GLOBALS['importSync'])){
            $GLOBALS['importSync'][]=stream_get_meta_data($handle)['uri'];
            if(count($GLOBALS['importSync'])===$GLOBALS['importFailAt'])return false;
        }
        return \fsync($handle);
    }
}
namespace {
    use Componenta\Filesystem\{DirectoryTransfer, DirectoryMetadataProviderInterface, TreeImportableDirectoryInterface};
    use Componenta\Filesystem\Exception\{EntryAlreadyExistsException, EntryNotFoundException, EntryTypeMismatchException, InvalidOperationException, InvalidPathException, SizeLimitExceededException, TransferSourceDeletionException, TransferStreamCleanupException, TraversalLimitExceededException, WriteException};
    use Componenta\Filesystem\Local\{FileMutationLockMode, FilePublicationMode, LocalFilesystem, WritableLocalFilesystem};
    use Componenta\Filesystem\Local\Exception\{PublicationSyncException, UnsafeEntryException};
    use Componenta\Filesystem\Local\Tests\NativeStream;
    use Componenta\Filesystem\Memory\MemoryFilesystem;
    use Psr\Http\Message\{StreamFactoryInterface, StreamInterface};

    require __DIR__.'/bootstrap.php';
    $base=sys_get_temp_dir().'/componenta-tree-transfer-'.bin2hex(random_bytes(12));mkdir($base,0700);
    try {
        foreach($factories as $factory){
            foreach([FileMutationLockMode::PerDirectory,FileMutationLockMode::Striped,FileMutationLockMode::Hierarchical] as $lockMode){
                $root=$base.'/root';mkdir($root,0700);
                $local=new WritableLocalFilesystem($root,$factory,maxTreeEntries:20,fileMutationLockMode:$lockMode);
                $memory=new MemoryFilesystem($factory);$memory->directory('src/empty')->create(true);$memory->directory('src/nested')->create();
                $src=$memory->directory('src');$src->file('0')->write("a\0b");$src->directory('nested')->file('data')->write('xy');$src->file('empty-file')->write('');
                $dest=$local->directory('dest');
                same(true,$dest instanceof TreeImportableDirectoryInterface);same(true,$dest instanceof DirectoryMetadataProviderInterface);
                fails(TraversalLimitExceededException::class,static fn()=>DirectoryTransfer::copy($src,$dest,5,5));same(false,$dest->exists());same([],iterator_to_array($local->stagingNames(),false));
                fails(SizeLimitExceededException::class,static fn()=>DirectoryTransfer::move($src,$dest,6,4));same(false,$dest->exists());same(true,$src->exists());same([],iterator_to_array($local->stagingNames(),false));
                fails(EntryNotFoundException::class,static fn()=>DirectoryTransfer::copy($src,$local->directory('missing/dest')));
                $importRenameFail=$root.'/dest';try{fails(WriteException::class,static fn()=>DirectoryTransfer::copy($src,$dest));same(false,$dest->exists());same([],iterator_to_array($local->stagingNames(),false));}finally{unset($importRenameFail);}
                DirectoryTransfer::copy($src,$dest,6,5);same("a\0b",$dest->file('0')->read());same('xy',$dest->directory('nested')->file('data')->read());same('',$dest->file('empty-file')->read());same(true,$dest->directory('empty')->exists());
                touch($root.'/dest',1700000000,1600000000);$meta=$dest->metadata();same(null,$meta->createdAt);same(1700000000,$meta->modifiedAt->getTimestamp());same(1600000000,$meta->accessedAt->getTimestamp());same('UTC',$meta->modifiedAt->getTimezone()->getName());
                fails(EntryAlreadyExistsException::class,static fn()=>DirectoryTransfer::move($src,$dest));same(true,$src->exists());
                $readonly=new LocalFilesystem($root,$factory);same(false,$readonly->directory('dest') instanceof TreeImportableDirectoryInterface);
                DirectoryTransfer::copy($readonly->directory('dest'),$memory->directory('roundtrip'),6,5);same('xy',$memory->file('roundtrip/nested/data')->read());
                $dest->deleteRecursively();DirectoryTransfer::move($src,$dest,6,5);same(false,$src->exists());same("a\0b",$dest->file('0')->read());
                $target=$memory->directory('target');DirectoryTransfer::move($dest,$target,6,5);same(false,$dest->exists());same('xy',$target->directory('nested')->file('data')->read());
                // Root copy contains logical entries only (no lock infrastructure).
                $local->directory('root-empty')->create();DirectoryTransfer::copy($readonly->root,$memory->directory('root-copy'),2,0);same(true,$memory->directory('root-copy/root-empty')->exists());
                fails(InvalidOperationException::class,static fn()=>DirectoryTransfer::move($local->root,$memory->directory('bad')));
                $local->file('occupied')->write('keep');fails(EntryAlreadyExistsException::class,static fn()=>DirectoryTransfer::copy($target,$local->directory('occupied')));same('keep',$local->file('occupied')->read());
                fails(EntryTypeMismatchException::class,static fn()=> $local->directory('occupied')->metadata());fails(EntryNotFoundException::class,static fn()=> $local->directory('missing')->metadata());
                symlink($root.'/root-empty',$root.'/link');try{fails(UnsafeEntryException::class,static fn()=> $local->directory('link')->metadata());}finally{unlink($root.'/link');}
                $memory->directory('unsafe')->create();$memory->file('unsafe/.componenta-tmp-bad')->write('x');fails(InvalidPathException::class,static fn()=>DirectoryTransfer::copy($memory->directory('unsafe'),$dest));same(false,$dest->exists());
                // A source close failure before publication must not expose any destination.
                $faultFactory=new class($factory) implements StreamFactoryInterface {
                    public bool $readFailure = false;
                    public function __construct(private StreamFactoryInterface $delegate){}
                    public function createStream(string $content=''):StreamInterface{return $this->delegate->createStream($content);}
                    public function createStreamFromFile(string $filename,string $mode='r'):StreamInterface{return $this->delegate->createStreamFromFile($filename,$mode);}
                    public function createStreamFromResource($resource):StreamInterface{
                        return new class($resource, $this->readFailure) extends NativeStream {
                            public function __construct($resource, private bool $readFailure) { parent::__construct($resource); }
                            public function read(int $length): string { if ($this->readFailure) throw new RuntimeException('injected read failure'); return parent::read($length); }
                            private bool $closed=false;
                            public function close():void{if($this->closed)return;$this->closed=true;parent::close();throw new RuntimeException('injected source close failure');}
                        };
                    }
                };
                $faultRoot=$base.'/fault';mkdir($faultRoot,0700);mkdir($faultRoot.'/fault',0700);file_put_contents($faultRoot.'/fault/f','abc');
                $fault=new LocalFilesystem($faultRoot,$faultFactory);
                $error=fails(TransferStreamCleanupException::class,static fn()=>DirectoryTransfer::copy($fault->directory('fault'),$dest));same(false,$error->destinationWritten);same(false,$dest->exists());same([],iterator_to_array($local->stagingNames(),false));same('abc',file_get_contents($faultRoot.'/fault/f'));
                $faultFactory->readFailure = true;
                $error=fails(TransferStreamCleanupException::class,static fn()=>DirectoryTransfer::copy($fault->directory('fault'),$dest));same(false,$error->destinationWritten);same(true,$error->operationFailure instanceof \Componenta\Filesystem\Exception\ReadException);same('injected source close failure',$error->cleanupFailure->getMessage());same(false,$dest->exists());same([],iterator_to_array($local->stagingNames(),false));
                $healthy=new LocalFilesystem($faultRoot,$factory);DirectoryTransfer::copy($healthy->directory('fault'),$dest,2,3);same('abc',$dest->file('f')->read());$dest->deleteRecursively();removeTree($faultRoot);
                fails(InvalidOperationException::class,static fn()=>DirectoryTransfer::copy($readonly->directory('root-empty'),$dest));
                $nestedRoot=new LocalFilesystem($root.'/root-empty',$factory);
                fails(InvalidOperationException::class,static fn()=>DirectoryTransfer::copy($nestedRoot->root,$dest));same(false,$dest->exists());
                // Synced: three files, three directories, staging container, destination parent.
                $synced=new WritableLocalFilesystem($root,$factory,publicationMode:FilePublicationMode::Synced,fileMutationLockMode:$lockMode);
                foreach([1,4,7,8,-1] as $at){
                    $importSync=[];$importFailAt=$at;
                    try{
                        if($at>0){$error=fails(PublicationSyncException::class,static fn()=>DirectoryTransfer::copy($target,$synced->directory('dest')));same($at>=7,$error->published);}
                        else DirectoryTransfer::copy($target,$synced->directory('dest'));
                        same($at>=7||$at===-1,$dest->exists());same($at>0?$at:8,count($importSync));same([],iterator_to_array($local->stagingNames(),false));
                    }finally{unset($importSync);$dest->deleteRecursively();}
                }
                $importSync=[];$importFailAt=7;
                try {
                    $error=fails(PublicationSyncException::class,static fn()=>DirectoryTransfer::move($target,$synced->directory('dest')));
                    same(true,$error->published);same(true,$target->exists());same('xy',$dest->directory('nested')->file('data')->read());
                } finally {unset($importSync);$dest->deleteRecursively();}
                if(function_exists('posix_geteuid')&&posix_geteuid()!==0){
                    $local->directory('denied')->create();$local->file('denied/f')->write('keep');chmod($root.'/denied',0500);
                    try{fails(TransferSourceDeletionException::class,static fn()=>DirectoryTransfer::move($local->directory('denied'),$memory->directory('saved')));same('keep',$memory->file('saved/f')->read());same('keep',$local->file('denied/f')->read());}finally{chmod($root.'/denied',0700);}
                }
                removeTree($root);
            }
        }
        printf("PASS cross-storage directory transfer and metadata: %d checks (%d stream factory variants)\n",$checks,count($factories));
    }finally{removeTree($base);}
}
