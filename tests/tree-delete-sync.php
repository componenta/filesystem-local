<?php

declare(strict_types=1);

namespace Componenta\Filesystem\Local {
    function fsync($handle): bool
    {
        $GLOBALS['batchEvents'][] = stream_get_meta_data($handle)['uri'];
        if (count($GLOBALS['batchEvents']) === $GLOBALS['batchFailAt']) return false;
        return \fsync($handle);
    }

    function unlink(string $path): bool
    {
        if (isset($GLOBALS['batchUnlinkFailAt']) && ++$GLOBALS['batchUnlinkCalls'] === $GLOBALS['batchUnlinkFailAt']) return false;
        $result = \unlink($path);
        // Model a runtime configuration change immediately after the first
        // successful namespace mutation, without simulating deletion.
        if ($result && ($GLOBALS['batchChangePcreAfterUnlink'] ?? false)) {
            $GLOBALS['batchChangePcreAfterUnlink'] = false;
            ini_set('pcre.backtrack_limit','0');
        }
        return $result;
    }
}

namespace {
    use Componenta\Filesystem\Exception\WriteException;
    use Componenta\Filesystem\Local\{FilePublicationMode, TreeDeletionSyncMode, WritableLocalFilesystem};
    use Componenta\Filesystem\Local\Exception\{NamespaceSyncException, PartialDirectoryDeletionException, PublicationSyncException};

    require __DIR__.'/bootstrap.php';
    $base = sys_get_temp_dir().'/componenta-delete-sync-'.bin2hex(random_bytes(12)); mkdir($base, 0700);
    try {
        foreach ($factories as $factory) {
            $batchEvents = []; $batchFailAt = -1;
            $atomic = new WritableLocalFilesystem($base, $factory);
            $strict = new WritableLocalFilesystem($base, $factory, publicationMode: FilePublicationMode::Synced);
            $batched = new WritableLocalFilesystem($base, $factory, publicationMode: FilePublicationMode::Synced, treeDeletionSyncMode: TreeDeletionSyncMode::PerParent);
            same(TreeDeletionSyncMode::PerEntry, $strict->treeDeletionSyncMode);
            same(TreeDeletionSyncMode::PerParent, $batched->treeDeletionSyncMode);
            $create = static function () use ($atomic): void {
                $atomic->directory('tree/sub')->create(true);
                foreach (['a','b','c'] as $name) $atomic->file('tree/sub/'.$name)->write($name);
                foreach (['x','y'] as $name) $atomic->file('tree/'.$name)->write($name);
            };
            $create(); $batchEvents = [];
            $strict->directory('tree')->deleteRecursively();
            same([$base.'/tree/sub',$base.'/tree/sub',$base.'/tree/sub',$base.'/tree',$base.'/tree',$base.'/tree',$base], $batchEvents);
            $create(); $batchEvents = [];
            $batched->directory('tree')->deleteRecursively();
            same([$base.'/tree/sub',$base.'/tree',$base], $batchEvents);
            same(false,$atomic->directory('tree')->exists());
            $batchEvents = []; $batched->directory('tree')->deleteRecursively(); same([], $batchEvents);
            // Errors are checked at batch boundaries, with exact progress.
            foreach ([1,2,3] as $at) {
                $create(); $batchEvents = []; $batchFailAt = $at;
                $error = fails(NamespaceSyncException::class, static fn() => $batched->directory('tree')->deleteRecursively());
                same([3,6,7][$at-1], $error->changedEntries);
                same($at === 3, $error->completed);
                same(['tree/sub','tree',''][$at-1], $error->directory->value);
                same(null, $error->operationFailure);
                same($at, count($batchEvents));
                same($at < 3, $atomic->directory('tree')->exists());
                same($at < 2, $atomic->directory('tree/sub')->exists());
                same(false, $atomic->file('tree/sub/a')->exists());
                same($at < 2, $atomic->file('tree/x')->exists());
                $batchFailAt = -1; $atomic->directory('tree')->deleteRecursively();
            }
            // If a later removal fails, already changed siblings are synchronized before returning.
            $create(); $batchEvents = []; $batchUnlinkCalls = 0; $batchUnlinkFailAt = 2;
            $error = fails(PartialDirectoryDeletionException::class, static fn() => $batched->directory('tree')->deleteRecursively());
            same(1, $error->removedEntries); same('tree/sub', $error->failedPath->parent->value);
            same([$base.'/tree/sub'], $batchEvents);
            same(2, count(scandir($base.'/tree/sub'))-2);
            unset($batchUnlinkFailAt); $atomic->directory('tree')->deleteRecursively();
            // Preserve both failures when flushing the partial group also fails.
            $create(); $batchEvents = []; $batchFailAt = 1; $batchUnlinkCalls = 0; $batchUnlinkFailAt = 2;
            $error = fails(NamespaceSyncException::class, static fn() => $batched->directory('tree')->deleteRecursively());
            same(false, $error->completed); same(1, $error->changedEntries);
            same('tree/sub', $error->directory->value);
            same(true, $error->operationFailure instanceof PartialDirectoryDeletionException);
            same(1, $error->operationFailure->removedEntries);
            same(true, $error->getPrevious() instanceof PublicationSyncException);
            unset($batchUnlinkFailAt); $batchFailAt = -1; $atomic->directory('tree')->deleteRecursively();
            // Failure before any successful removal cannot request synchronization.
            $create(); $batchEvents = []; $batchUnlinkCalls = 0; $batchUnlinkFailAt = 1;
            fails(WriteException::class, static fn() => $batched->directory('tree')->deleteRecursively());
            same([], $batchEvents); same(3, count(scandir($base.'/tree/sub'))-2);
            unset($batchUnlinkFailAt); $atomic->directory('tree')->deleteRecursively();
            // All logical synchronization addresses must be admitted before
            // the first deletion. A later PCRE failure must not interrupt
            // synchronization or leave a dirty parent without a typed result.
            foreach([$strict,$batched] as $storage){
                $create();$batchEvents=[];
                $oldLimit=ini_get('pcre.backtrack_limit');
                $tree=$storage->directory('tree');
                $batchChangePcreAfterUnlink=true;
                $failure=null;
                try{$tree->deleteRecursively();}
                catch(Throwable $e){$failure=$e::class.': '.$e->getMessage();}
                finally{
                    $batchChangePcreAfterUnlink=false;
                    if($oldLimit!==false)ini_set('pcre.backtrack_limit',$oldLimit);
                }
                same(null,$failure,'No fallible path derivation after removal has begun.');
                same(false,$tree->exists());
                same($storage===$strict
                    ?[$base.'/tree/sub',$base.'/tree/sub',$base.'/tree/sub',$base.'/tree',$base.'/tree',$base.'/tree',$base]
                    :[$base.'/tree/sub',$base.'/tree',$base],$batchEvents);
            }
            // The alternative policy does not enable fsync in Atomic mode.
            $create(); $batchEvents = [];
            (new WritableLocalFilesystem($base, $factory, treeDeletionSyncMode: TreeDeletionSyncMode::PerParent))->directory('tree')->deleteRecursively();
            same([], $batchEvents);
        }
        printf("PASS batched tree deletion: %d checks (%d stream factory variants)\n", $checks, count($factories));
    } finally { unset($batchUnlinkFailAt); removeTree($base); }
}
