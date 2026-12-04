<?php

declare(strict_types=1);

namespace Componenta\Filesystem\Local {
    // Record exact directory paths. Successful calls reach the native filesystem.
    function fsync($handle): bool
    {
        $GLOBALS['namespaceEvents'][] = stream_get_meta_data($handle)['uri'];
        if (count($GLOBALS['namespaceEvents']) === $GLOBALS['namespaceFailAt']) return false;
        return \fsync($handle);
    }

    function mkdir(string $path, int $permissions = 0777, bool $recursive = false): bool
    {
        if ($path === ($GLOBALS['namespaceMkdirFail'] ?? null)) return false;
        $result = \mkdir($path, $permissions, $recursive);
        if ($result && $path === ($GLOBALS['namespaceChangePcreAfterMkdir'] ?? null)) {
            unset($GLOBALS['namespaceChangePcreAfterMkdir']);
            ini_set('pcre.backtrack_limit','0');
        }
        return $result;
    }

    function rename(string $from, string $to): bool
    {
        return $to === ($GLOBALS['namespaceRenameFail'] ?? null) ? false : \rename($from, $to);
    }

    function rmdir(string $path): bool
    {
        return $path === ($GLOBALS['namespaceRemoveFail'] ?? null) ? false : \rmdir($path);
    }

    function fclose($handle): bool
    {
        $fail = ($GLOBALS['namespaceCloseFail'] ?? null) === stream_get_meta_data($handle)['uri'];
        $ok = \fclose($handle);
        return $fail ? false : $ok;
    }
}

namespace {
    use Componenta\Filesystem\Exception\{DirectoryNotEmptyException, WriteException};
    use Componenta\Filesystem\Local\{FilePublicationMode, WritableLocalFilesystem};
    use Componenta\Filesystem\Local\Exception\{MutationCleanupException, NamespaceSyncException, PartialDirectoryCreationException, PartialDirectoryDeletionException, PublicationSyncException};
    use Componenta\Filesystem\StoragePath;

    require __DIR__.'/bootstrap.php';
    $base = sys_get_temp_dir().'/componenta-namespace-sync-'.bin2hex(random_bytes(12)); mkdir($base, 0700);
    try {
        foreach ($factories as $factory) {
            $namespaceEvents = []; $namespaceFailAt = -1;
            $atomic = new WritableLocalFilesystem($base, $factory);
            $synced = new WritableLocalFilesystem($base, $factory, publicationMode: FilePublicationMode::Synced);
            $atomic->directory('a')->create(); $atomic->directory('b')->create();
            $atomic->file('a/file')->write('content');
            same([], $namespaceEvents);

            // File moves sync the destination parent before the source parent, deduplicating equal parents.
            $synced->file('a/file')->moveTo(new StoragePath('b/file'));
            same([$base.'/b', $base.'/a'], $namespaceEvents);
            same(false, $synced->file('a/file')->exists()); same('content', $synced->file('b/file')->read());
            $namespaceEvents = [];
            $synced->file('b/file')->moveTo(new StoragePath('b/renamed'));
            same([$base.'/b'], $namespaceEvents);
            $namespaceEvents = [];
            $synced->file('b/renamed')->delete(); $synced->file('b/renamed')->delete();
            same([$base.'/b'], $namespaceEvents);

            // A failed native rename does not request fsync or report a completed move.
            $atomic->file('a/file')->write('content');
            $namespaceEvents = []; $namespaceRenameFail = $base.'/b/file';
            fails(WriteException::class, static fn() => $synced->file('a/file')->moveTo(new StoragePath('b/file')));
            unset($namespaceRenameFail); same([], $namespaceEvents); same('content', $atomic->file('a/file')->read());
            foreach ([1, 2] as $at) {
                $namespaceEvents = []; $namespaceFailAt = $at;
                $error = fails(NamespaceSyncException::class, static fn() => $synced->file('a/file')->moveTo(new StoragePath('b/file')));
                same(true, $error->completed); same(1, $error->changedEntries);
                same($at === 1 ? 'b' : 'a', $error->directory->value); same($at, count($namespaceEvents));
                same(true, $error->getPrevious() instanceof PublicationSyncException);
                same(false, $atomic->file('a/file')->exists()); same('content', $atomic->file('b/file')->read());
                $namespaceFailAt = -1; $atomic->file('b/file')->moveTo(new StoragePath('a/file'));
            }
            // File delete sync failure occurs after actual deletion.
            $namespaceEvents = []; $namespaceFailAt = 1;
            $error = fails(NamespaceSyncException::class, static fn() => $synced->file('a/file')->delete());
            same(true, $error->completed); same(1, $error->changedEntries); same('a', $error->directory->value);
            same(false, $atomic->file('a/file')->exists());
            $namespaceEvents = []; $synced->file('a/file')->delete(); same([], $namespaceEvents);
            $namespaceFailAt = -1;

            // Creation persists each newly created directory and its parent. Existing entries are no-ops.
            $namespaceEvents = [];
            $synced->directory('a/new/deep')->create(true);
            same([$base.'/a/new', $base.'/a', $base.'/a/new/deep', $base.'/a/new'], $namespaceEvents);
            $namespaceEvents = []; $synced->directory('a/new/deep')->create(true); $synced->root->create(); same([], $namespaceEvents);
            $namespaceEvents = [];
            fails(DirectoryNotEmptyException::class, static fn() => $synced->directory('a/new')->delete()); same([], $namespaceEvents);
            $synced->directory('a/new/deep')->delete(); same([$base.'/a/new'], $namespaceEvents);
            $atomic->directory('a/new')->delete();
            foreach ([1, 2, 3, 4] as $at) {
                $namespaceEvents = []; $namespaceFailAt = $at;
                $error = fails(NamespaceSyncException::class, static fn() => $synced->directory('a/new/deep')->create(true));
                same($at >= 3, $error->completed); same($at >= 3 ? 2 : 1, $error->changedEntries);
                same(['a/new','a','a/new/deep','a/new'][$at-1], $error->directory->value);
                same(true, $atomic->directory('a/new')->exists()); same($at >= 3, $atomic->directory('a/new/deep')->exists());
                same($at, count($namespaceEvents)); $namespaceFailAt = -1; $atomic->directory('a/new')->deleteRecursively();
            }
            // Native failure during recursive creation reports exact partial progress in either mode.
            foreach ([$atomic, $synced] as $storage) {
                $namespaceEvents = []; $namespaceMkdirFail = $base.'/a/new/deep';
                $error = fails(PartialDirectoryCreationException::class, static fn() => $storage->directory('a/new/deep')->create(true));
                same(1, $error->createdEntries); same('a/new/deep', $error->failedPath->value);
                same(true, $atomic->directory('a/new')->exists()); same(false, $atomic->directory('a/new/deep')->exists());
                same($storage === $atomic ? [] : [$base.'/a/new', $base.'/a'], $namespaceEvents);
                unset($namespaceMkdirFail); $atomic->directory('a/new')->delete();
            }
            $namespaceEvents = []; $namespaceMkdirFail = $base.'/a/no';
            fails(WriteException::class, static fn() => $synced->directory('a/no')->create()); same([], $namespaceEvents); unset($namespaceMkdirFail);

            // Synchronization must use parent addresses admitted before mkdir.
            // Simulate a runtime validation failure after real native creation.
            foreach([false,true] as $exclusive){
                $name=$exclusive?'exclusive-precommit':'ordinary-precommit';
                $directory=$synced->directory('a/'.$name);
                $oldLimit=ini_get('pcre.backtrack_limit');
                $namespaceEvents=[];$namespaceChangePcreAfterMkdir=$base.'/a/'.$name;
                $failure=null;
                try{$exclusive?$directory->createExclusive():$directory->create();}
                catch(Throwable $e){$failure=$e::class.': '.$e->getMessage();}
                finally{
                    unset($namespaceChangePcreAfterMkdir);
                    if($oldLimit!==false)ini_set('pcre.backtrack_limit',$oldLimit);
                }
                same(null,$failure,'No fallible parent derivation after successful mkdir.');
                same(true,$directory->exists());
                same([$base.'/a/'.$name,$base.'/a'],$namespaceEvents);
                $atomic->directory('a/'.$name)->delete();
            }
            // The first recursive creation must be synchronized even when
            // the next child's admission fails. Preserve partial progress.
            $directory=$synced->directory('a/partial-precommit/deep');
            $oldLimit=ini_get('pcre.backtrack_limit');
            $namespaceEvents=[];$namespaceChangePcreAfterMkdir=$base.'/a/partial-precommit';
            try{
                $error=fails(PartialDirectoryCreationException::class,static fn()=>$directory->create(true));
            }finally{
                unset($namespaceChangePcreAfterMkdir);
                if($oldLimit!==false)ini_set('pcre.backtrack_limit',$oldLimit);
            }
            same(1,$error->createdEntries);
            same('a/partial-precommit/deep',$error->failedPath->value);
            same(true,$error->getPrevious() instanceof \Componenta\Filesystem\Exception\InvalidPathException);
            same([$base.'/a/partial-precommit',$base.'/a'],$namespaceEvents);
            same(true,$atomic->directory('a/partial-precommit')->exists());
            same(false,$directory->exists());
            $atomic->directory('a/partial-precommit')->delete();

            // Directory moves also sync the moved directory; old contents are not recursively fsynced.
            $atomic->directory('a/tree/sub')->create(true); $atomic->file('a/tree/sub/file')->write('content');
            $namespaceEvents = [];
            $synced->directory('a/tree')->moveTo(new StoragePath('b/tree'));
            same([$base.'/b/tree', $base.'/b', $base.'/a'], $namespaceEvents);
            same('content', $synced->file('b/tree/sub/file')->read());
            $namespaceEvents = [];
            $synced->directory('b/tree')->moveTo(new StoragePath('b/renamed'));
            same([$base.'/b/renamed', $base.'/b'], $namespaceEvents);
            $atomic->directory('b/renamed')->moveTo(new StoragePath('a/tree'));
            foreach ([1, 2, 3] as $at) {
                $namespaceEvents = []; $namespaceFailAt = $at;
                $error = fails(NamespaceSyncException::class, static fn() => $synced->directory('a/tree')->moveTo(new StoragePath('b/tree')));
                same(true, $error->completed); same(1, $error->changedEntries);
                same(['b/tree','b','a'][$at-1], $error->directory->value);
                same($at, count($namespaceEvents)); same(false, $atomic->directory('a/tree')->exists()); same('content', $atomic->file('b/tree/sub/file')->read());
                $namespaceFailAt = -1; $atomic->directory('b/tree')->moveTo(new StoragePath('a/tree'));
            }
            // Sync descriptor cleanup is distinct from failure of the namespace syscall.
            $namespaceEvents = []; $namespaceCloseFail = $base.'/b/tree';
            $error = fails(NamespaceSyncException::class, static fn() => $synced->directory('a/tree')->moveTo(new StoragePath('b/tree')));
            same(true, $error->completed); same(1, $error->changedEntries); same('b/tree', $error->directory->value);
            same(true, $error->getPrevious() instanceof MutationCleanupException);
            same([$base.'/b/tree'], $namespaceEvents);
            unset($namespaceCloseFail);
            same('content', $atomic->file('b/tree/sub/file')->read());
            $atomic->directory('b/tree')->moveTo(new StoragePath('a/tree'));

            // Child-before-parent deletion syncs the still-existing parent after each removal.
            $namespaceEvents = [];
            $synced->directory('a/tree')->deleteRecursively();
            same([$base.'/a/tree/sub', $base.'/a/tree', $base.'/a'], $namespaceEvents);
            same(false, $synced->directory('a/tree')->exists());
            $namespaceEvents = []; $synced->directory('a/tree')->deleteRecursively(); same([], $namespaceEvents);
            foreach ([1, 2, 3] as $at) {
                $atomic->directory('a/tree/sub')->create(true); $atomic->file('a/tree/sub/file')->write('content');
                $namespaceEvents = []; $namespaceFailAt = $at;
                $error = fails(NamespaceSyncException::class, static fn() => $synced->directory('a/tree')->deleteRecursively());
                same($at === 3, $error->completed); same($at, $error->changedEntries);
                same(['a/tree/sub','a/tree','a'][$at-1], $error->directory->value);
                same(false, $atomic->file('a/tree/sub/file')->exists()); same($at < 2, $atomic->directory('a/tree/sub')->exists()); same($at < 3, $atomic->directory('a/tree')->exists());
                $namespaceFailAt = -1; $atomic->directory('a/tree')->deleteRecursively();
            }
            // A native deletion failure after successful syncs still reports exact partial deletion.
            $atomic->directory('a/tree/sub')->create(true); $atomic->file('a/tree/sub/file')->write('content');
            $namespaceEvents = []; $namespaceRemoveFail = $base.'/a/tree/sub';
            $error = fails(PartialDirectoryDeletionException::class, static fn() => $synced->directory('a/tree')->deleteRecursively());
            same(1, $error->removedEntries); same('a/tree/sub', $error->failedPath->value);
            same([$base.'/a/tree/sub'], $namespaceEvents);
            same(false, $atomic->file('a/tree/sub/file')->exists()); same(true, $atomic->directory('a/tree/sub')->exists());
            unset($namespaceRemoveFail); $atomic->directory('a/tree')->deleteRecursively();

            // Close failures while syncing and releasing locks retain partial progress in their cause.
            $namespaceEvents = []; $namespaceFailAt = 1; $namespaceCloseFail = $base;
            $error = fails(MutationCleanupException::class, static fn() => $synced->directory('partial/deep')->create(true));
            same(null, $error->committed); same(true, $error->operationFailure instanceof NamespaceSyncException);
            same(false, $error->operationFailure->completed); same(1, $error->operationFailure->changedEntries);
            unset($namespaceCloseFail); $namespaceFailAt = -1;
            same(true, $atomic->directory('partial')->exists()); same(false, $atomic->directory('partial/deep')->exists());
            $atomic->directory('partial')->delete();
            $namespaceEvents = []; $synced->directory('a')->delete(); $synced->directory('b')->delete(); same([$base,$base], $namespaceEvents);
        }
        printf("PASS namespace sync: %d checks (%d stream factory variants)\n", $checks, count($factories));
    } finally { removeTree($base); }
}
