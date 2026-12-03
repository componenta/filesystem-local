<?php

declare(strict_types=1);

namespace Componenta\Filesystem\Local {
    function rename(string $from,string $to): bool
    {
        if (($GLOBALS['batchRenameFailure']??null)===$to) return false;
        return \rename($from,$to);
    }
    function opendir(string $path) {
        if (($GLOBALS['batchObservedParent']??null)===$path) ++$GLOBALS['batchParentScans'];
        return \opendir($path);
    }
    function fclose($stream): bool
    {
        $uri=stream_get_meta_data($stream)['uri'];
        $ok=\fclose($stream);
        if (($GLOBALS['batchLockCloseFailure']??null)===$uri) return false;
        return $ok;
    }
    function fsync($stream): bool
    {
        if (($GLOBALS['batchSyncFailure']??false) && stream_get_meta_data($stream)['uri']===$GLOBALS['batchObservedParent']) return false;
        return \fsync($stream);
    }
}

namespace {
    use Componenta\Filesystem\Exception\{EntryAlreadyExistsException,EntryNotFoundException,InvalidPathException,SizeLimitExceededException,TraversalLimitExceededException};
    use Componenta\Filesystem\Local\{FileMutationLockMode,FilePublicationMode,WritableLocalFilesystem};
    use Componenta\Filesystem\Local\Exception\{MutationBusyException,MutationCleanupException,PartialFileCreationException,UnsafeEntryException};

    require __DIR__.'/bootstrap.php';
    $root=sys_get_temp_dir().'/componenta-batch-create-'.bin2hex(random_bytes(12));
    mkdir($root,0700);
    $batchRenameFailure=null;$batchObservedParent=null;$batchParentScans=0;$batchSyncFailure=false;
    try {
        foreach ($factories as $factory) {
            foreach(FileMutationLockMode::cases() as $mode) {
                $native=$root.'/case';mkdir($native,0700);
                try {
                    $fs=new WritableLocalFilesystem($native,$factory,fileMutationLockMode:$mode);
                    $dir=$fs->directory('work');$dir->create();
                    $dir->file('existing')->write('old');
                    $batchObservedParent=$native.'/work';$batchParentScans=0;
                    $files=[];
                    for($i=0;$i<128;++$i)$files[]=[(string)$i,pack('n',$i)];
                    $dir->createFiles($files,maxEntries:128,maxBytes:256);
                    same(1,$batchParentScans,'Exactly one absence scan for the complete batch');
                    foreach($files as [$name,$bytes])same($bytes,$dir->file($name)->read());
                    same('old',$dir->file('existing')->read());
                    $before=paths($dir);
                    // Invalid budgets are rejected before even starting the input iterable.
                    foreach ([[0,null],[-1,null],[1,-1]] as [$entries,$bytes]) {
                        $consumed=false;
                        $unstarted=(static function()use(&$consumed):Generator{
                            $consumed=true;yield ['never','x'];
                        })();
                        fails(InvalidArgumentException::class,static fn()=>$dir->createFiles($unstarted,maxEntries:$entries,maxBytes:$bytes));
                        same(false,$consumed);
                        same($before,paths($dir));
                    }
                    $batchParentScans=0;
                    $dir->createFiles([],maxEntries:1,maxBytes:0);
                    $fs->directory('absent')->createFiles([]);
                    same(0,$batchParentScans);
                    // Repeated iterator keys are irrelevant; basenames are the identity.
                    $dir->createFiles((static function():Generator{
                        yield 0=>['repeat-key-a','a'];yield 0=>['repeat-key-b','b'];
                    })(),maxEntries:2,maxBytes:2);
                    same('a',$dir->file('repeat-key-a')->read());same('b',$dir->file('repeat-key-b')->read());
                    $dir->file('repeat-key-a')->delete();$dir->file('repeat-key-b')->delete();
                    same($before,paths($dir));
                    foreach([
                        [EntryAlreadyExistsException::class,static fn()=>$dir->createFiles([['new','x'],['existing','y']])],
                        [EntryAlreadyExistsException::class,static fn()=>$dir->createFiles([['existing','overwrite'],['new','x']])],
                        [InvalidArgumentException::class,static fn()=>$dir->createFiles([['new','x'],['new','y']])],
                        [InvalidArgumentException::class,static fn()=>$dir->createFiles([['new',null]])],
                        [InvalidArgumentException::class,static fn()=>$dir->createFiles([null])],
                        [InvalidArgumentException::class,static fn()=>$dir->createFiles(['new'])],
                        // Both numeric keys and string values exist, but the
                        // reversed insertion order is not a two-element list.
                        [InvalidArgumentException::class,static fn()=>$dir->createFiles([[1=>'x',0=>'new']])],
                        [InvalidArgumentException::class,static fn()=>$dir->createFiles([['name'=>'new','content'=>'x']])],
                        [InvalidArgumentException::class,static fn()=>$dir->createFiles([['new']])],
                        [InvalidArgumentException::class,static fn()=>$dir->createFiles([['new','x','extra']])],
                        [InvalidArgumentException::class,static fn()=>$dir->createFiles([[1,'x']])],
                        [InvalidArgumentException::class,static fn()=>$dir->createFiles([['new',new stdClass()]])],
                        [InvalidArgumentException::class,static fn()=>$dir->createFiles([['new','x'],[0=>'other',2=>'y']])],
                        [InvalidPathException::class,static fn()=>$dir->createFiles([['new','x'],['../escape','y']])],
                        [InvalidPathException::class,static fn()=>$dir->createFiles([['.componenta-tmp-forbidden','x']])],
                        [TraversalLimitExceededException::class,static fn()=>$dir->createFiles([['new','x'],['new2','y']],maxEntries:1)],
                        [SizeLimitExceededException::class,static fn()=>$dir->createFiles([['new','x'],['new2','y']],maxBytes:1)],
                        [EntryNotFoundException::class,static fn()=>$fs->directory('missing')->createFiles([['new','x']])],
                    ] as [$type,$operation]) {
                        try {
                            fails($type,$operation);
                        } catch (Throwable $failure) {
                            throw new RuntimeException('Batch rejection did not match '.$type,previous:$failure);
                        }
                        same($before,paths($dir));
                    }
                    symlink($batchObservedParent,$batchObservedParent.'/unsafe');
                    try {
                        fails(UnsafeEntryException::class,static fn()=>$dir->createFiles([['new','x'],['unsafe','y']]));
                        same(false,$dir->file('new')->exists());
                    } finally { unlink($batchObservedParent.'/unsafe'); }
                    // A directory at the requested basename is a collision;
                    // a hard link is rejected even though no content is opened.
                    $dir->directory('occupied')->create();
                    fails(EntryAlreadyExistsException::class,static fn()=>$dir->createFiles([['new','x'],['occupied','y']]));
                    same(false,$dir->file('new')->exists());
                    $dir->directory('occupied')->delete();
                    link($batchObservedParent.'/existing',$batchObservedParent.'/hard');
                    try {
                        fails(UnsafeEntryException::class,static fn()=>$dir->createFiles([['new','x'],['hard','y']]));
                        same(false,$dir->file('new')->exists());
                    } finally { unlink($batchObservedParent.'/hard'); }
                    same('old',$dir->file('existing')->read());
                    // Packed columns preserve exact association and publication
                    // order for Unicode, numeric names and binary/empty data.
                    $mixed=[['é',"é\0"],['😀',''],['01',"\xff"],['-0','0']];
                    $dir->createFiles($mixed,maxEntries:4,maxBytes:5);
                    foreach($mixed as [$name,$bytes])same($bytes,$dir->file($name)->read());
                    foreach($mixed as [$name,$bytes])$dir->file($name)->delete();
                    same($before,paths($dir));
                    // Input is completely consumed before admission, even on failure.
                    $broken=(static function():Generator {yield ['new','x'];throw new RuntimeException('input failed');})();
                    fails(RuntimeException::class,static fn()=>$dir->createFiles($broken));
                    same($before,paths($dir));
                    $batchRenameFailure=$batchObservedParent.'/second';
                    $e=fails(PartialFileCreationException::class,static fn()=>$dir->createFiles([['first','1'],['second','2'],['third','3']]));
                    same(1,$e->completedFiles);same('work/second',$e->failedPath->value);same(false,$e->failedFilePublished);
                    same('1',$dir->file('first')->read());same(false,$dir->file('second')->exists());same(false,$dir->file('third')->exists());
                    same([],iterator_to_array($fs->stagingNames('work'),false));
                    $batchRenameFailure=null;
                    // Closing a root barrier after an operation failure must
                    // preserve both the batch progress and the cleanup error.
                    foreach ([false,true] as $partial) {
                        $firstName=$partial?'partial-before':'never-published';
                        $lastName=$partial?'partial-failed':'never-attempted';
                        $batchRenameFailure=$batchObservedParent.'/'.($partial?$lastName:$firstName);
                        $batchLockCloseFailure=$native;
                        try {
                            $cleanup=fails(MutationCleanupException::class,static fn()=>$dir->createFiles([[$firstName,'a'],[$lastName,'b']]));
                        } finally {$batchRenameFailure=null;$batchLockCloseFailure=null;}
                        same($partial?null:false,$cleanup->committed);
                        same(true,$cleanup->operationFailure instanceof PartialFileCreationException);
                        same($partial?1:0,$cleanup->operationFailure->completedFiles);
                        same(false,$cleanup->operationFailure->failedFilePublished);
                        same('work/'.($partial?$lastName:$firstName),$cleanup->operationFailure->failedPath->value);
                        same(true,$cleanup->cleanupFailure instanceof \Componenta\Filesystem\Exception\WriteException);
                        same($partial,$dir->file($firstName)->exists());
                        same(false,$dir->file($lastName)->exists());
                        same([],iterator_to_array($fs->stagingNames('work'),false));
                    }
                    $batchLockCloseFailure=$native;
                    try {
                        $cleanup=fails(MutationCleanupException::class,static fn()=>$dir->createFiles([['completed-a','a'],['completed-b','b']]));
                    } finally {$batchLockCloseFailure=null;}
                    same(true,$cleanup->committed);same(null,$cleanup->operationFailure);
                    same('a',$dir->file('completed-a')->read());same('b',$dir->file('completed-b')->read());
                    $synced=new WritableLocalFilesystem($native,$factory,publicationMode:FilePublicationMode::Synced,fileMutationLockMode:$mode);
                    $batchSyncFailure=true;
                    $e=fails(PartialFileCreationException::class,static fn()=>$synced->directory('work')->createFiles([['published','p'],['not-attempted','x']]));
                    same(0,$e->completedFiles);same(true,$e->failedFilePublished);
                    same('p',$dir->file('published')->read());same(false,$dir->file('not-attempted')->exists());
                    same([],iterator_to_array($fs->stagingNames('work'),false));
                    $batchSyncFailure=false;
                    $dir->createFiles([['zero','']],maxBytes:0);
                    same('',$dir->file('zero')->read());
                } finally {
                    $batchRenameFailure=null;$batchObservedParent=null;$batchSyncFailure=false;
                    removeTree($native);
                }
            }
        }
        printf("PASS batched file creation: %d checks\n",$checks);
    } finally { removeTree($root); }
}
