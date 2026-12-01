<?php

declare(strict_types=1);

namespace Componenta\Filesystem\Local {
    // Faults only in this test process; successful operations use native I/O.
    function stream_copy_to_stream($from, $to): int|false
    {
        if (++$GLOBALS['treeCopyCalls'] === $GLOBALS['treeCopyFailAt']) {
            fwrite($to, 'partial');
            return false;
        }
        return \stream_copy_to_stream($from, $to);
    }

    function unlink(string $path): bool
    {
        if (isset($GLOBALS['treeDeleteFailAt']) && ++$GLOBALS['treeDeleteCalls'] === $GLOBALS['treeDeleteFailAt']) return false;
        return \unlink($path);
    }

    function rmdir(string $path): bool
    {
        if (isset($GLOBALS['treeDeleteFailAt']) && ++$GLOBALS['treeDeleteCalls'] === $GLOBALS['treeDeleteFailAt']) return false;
        return \rmdir($path);
    }

    function rename(string $from, string $to): bool
    {
        if (isset($GLOBALS['treeRenameTarget']) && $to === $GLOBALS['treeRenameTarget']) {
            $GLOBALS['treeRenameObserved'] = [is_dir($from), is_dir($to), is_file($from.'/deep/x')];
            return false;
        }
        return \rename($from, $to);
    }

    function fsync($handle): bool
    {
        $GLOBALS['treeSyncEvents'][] = [(fstat($handle)['mode'] & 0170000) === 0040000 ? 'dir' : 'file', is_dir($GLOBALS['treeTarget'])];
        if (count($GLOBALS['treeSyncEvents']) === $GLOBALS['treeSyncFailAt']) return false;
        return \fsync($handle);
    }
}

namespace {
    use Componenta\Filesystem\{CopyableDirectoryInterface, DirectoryTraversalMode, MovableDirectoryInterface, RecursiveDeletableDirectoryInterface, StoragePath};
    use Componenta\Filesystem\Exception\{EntryAlreadyExistsException, EntryNotFoundException, EntryTypeMismatchException, InvalidOperationException, InvalidPathException, WriteException};
    use Componenta\Filesystem\Local\{FilePublicationMode, LocalFilesystem, WritableLocalFilesystem};
    use Componenta\Filesystem\Local\Exception\{MutationBusyException, MutationCleanupException, PartialDirectoryDeletionException, PublicationSyncException, UnsafeEntryException};

    require __DIR__.'/bootstrap.php';
    $base = sys_get_temp_dir().'/componenta-tree-'.bin2hex(random_bytes(12)); mkdir($base, 0700);
    try {
        foreach ($factories as $factory) {
            $treeCopyCalls = 0; $treeCopyFailAt = -1; $treeSyncEvents = []; $treeSyncFailAt = -1;
            $root = $base.'/root'; mkdir($root, 0700);
            $storage = new WritableLocalFilesystem($root, $factory);
            $ro = new LocalFilesystem($root, $factory);
            $source = $storage->directory('source'); $source->directory('deep')->create(true);
            $source->directory('deep')->directory('empty')->create();
            $source->file('0')->write(''); $source->file('data')->write("abc\0\xff");
            $source->directory('deep')->file('x')->write(str_repeat('0123456789', 16000));
            $recursive = DirectoryTraversalMode::Recursive;
            $expected = ['source/0', 'source/data', 'source/deep', 'source/deep/empty', 'source/deep/x'];
            same($expected, paths($source->getIterator()->withMode($recursive)));
            foreach ([CopyableDirectoryInterface::class, MovableDirectoryInterface::class, RecursiveDeletableDirectoryInterface::class] as $cap) {
                same(true, $source instanceof $cap); same(false, $ro->directory('source') instanceof $cap);
            }
            $copy = $source->copyTo(new StoragePath('copy'));
            same('copy', $copy->path->value); same('source', $source->path->value);
            same(['copy/0', 'copy/data', 'copy/deep', 'copy/deep/empty', 'copy/deep/x'], paths($copy->getIterator()->withMode($recursive)));
            same('', $copy->file('0')->read()); same("abc\0\xff", $copy->file('data')->read());
            same($source->directory('deep')->file('x')->read(), $copy->directory('deep')->file('x')->read());
            clearstatcache(true); same(0700, fileperms($root.'/copy/deep') & 0777); same(0600, fileperms($root.'/copy/data') & 0777);
            $copy->file('data')->write('changed'); same("abc\0\xff", $source->file('data')->read());
            $inode = stat($root.'/copy')['ino']; $fileInode = stat($root.'/copy/data')['ino'];
            $stream = $copy->file('data')->readStream();
            $moved = $copy->moveTo(new StoragePath('moved'));
            same(false, $copy->exists()); same('moved', $moved->path->value); same('copy', $copy->path->value);
            same('changed', $stream->getContents()); $stream->close();
            clearstatcache(true); same($inode, stat($root.'/moved')['ino']); same($fileInode, stat($root.'/moved/data')['ino']);
            $moved->deleteRecursively(); $moved->deleteRecursively(); same(false, $moved->exists());
            same($expected, paths($source->getIterator()->withMode($recursive)));
            $storage->file('source-sibling')->write('occupied');
            foreach (['copyTo', 'moveTo'] as $method) {
                foreach (['', 'source', 'source/deep/child'] as $dest) fails(InvalidOperationException::class, static fn() => $source->$method(new StoragePath($dest)));
                fails(InvalidOperationException::class, static fn() => $storage->root->$method(new StoragePath('other')));
                fails(EntryAlreadyExistsException::class, static fn() => $source->directory('deep')->$method(new StoragePath('source')));
                fails(EntryAlreadyExistsException::class, static fn() => $source->$method(new StoragePath('source-sibling')));
                fails(EntryNotFoundException::class, static fn() => $source->$method(new StoragePath('missing/destination')));
                fails(EntryNotFoundException::class, static fn() => $storage->directory('absent')->$method(new StoragePath('destination')));
                fails(EntryTypeMismatchException::class, static fn() => $storage->directory('source-sibling')->$method(new StoragePath('destination')));
            }
            fails(InvalidOperationException::class, static fn() => $storage->root->deleteRecursively());
            fails(EntryTypeMismatchException::class, static fn() => $storage->directory('source-sibling')->deleteRecursively());
            same('occupied', $storage->file('source-sibling')->read());

            // Unsupported descendants must fail all three operations before mutation.
            file_put_contents($base.'/outside', 'secret');
            $invalids = ['bad-link', 'bad-hard', '.componenta-tmp-orphan', 'bad:name'];
            symlink($base.'/outside', $root.'/source/bad-link');
            foreach ($invalids as $name) {
                $native = $root.'/source/'.$name;
                if ($name === 'bad-hard') link($base.'/outside', $native);
                if ($name === '.componenta-tmp-orphan') mkdir($native, 0700);
                if ($name === 'bad:name') file_put_contents($native, 'invalid');
                $error = $name === 'bad:name' ? InvalidPathException::class : UnsafeEntryException::class;
                fails($error, static fn() => $source->copyTo(new StoragePath('refused')));
                fails($error, static fn() => $source->moveTo(new StoragePath('refused')));
                fails($error, static fn() => $source->deleteRecursively());
                same(false, $storage->directory('refused')->exists()); same("abc\0\xff", $source->file('data')->read());
                same('secret', file_get_contents($base.'/outside'));
                if (is_dir($native)) rmdir($native); else unlink($native);
            }
            if (function_exists('posix_mkfifo')) {
                posix_mkfifo($root.'/source/fifo',0600);
                fails(UnsafeEntryException::class, static fn() => $source->deleteRecursively());
                same(true, $source->file('data')->exists()); unlink($root.'/source/fifo');
            }
            // File content I/O fails after a partial staging write; no destination or staging remnant.
            $treeCopyCalls = 0; $treeCopyFailAt = 2;
            fails(WriteException::class, static fn() => $source->copyTo(new StoragePath('failed-copy')));
            same(2, $treeCopyCalls); same(['.','..','source','source-sibling'], scandir($root));
            same($expected, paths($source->getIterator()->withMode($recursive)));
            // A cleanup fault must preserve both failures and report no publication.
            $treeCopyCalls = 0; $treeCopyFailAt = 1; $treeDeleteCalls = 0; $treeDeleteFailAt = 1;
            $cleanup = fails(MutationCleanupException::class, static fn() => $source->copyTo(new StoragePath('cleanup-failed')));
            same(false, $cleanup->committed); same(true, $cleanup->operationFailure instanceof WriteException);
            same(true, $cleanup->cleanupFailure instanceof WriteException);
            same(false, $storage->directory('cleanup-failed')->exists());
            unset($treeDeleteFailAt);
            $orphans = glob($root.'/.componenta-tmp-*'); same(1,count($orphans)); removeTree($orphans[0]);
            $treeCopyFailAt = -1;
            $treeRenameTarget = $root.'/failed-publish';
            fails(WriteException::class, static fn() => $source->copyTo(new StoragePath('failed-publish')));
            same([true,false,true], $treeRenameObserved);
            same(['.','..','source','source-sibling'], scandir($root));
            unset($treeRenameTarget);
            // A large regular file is copied natively and verified without materializing it in PHP.
            $big = $storage->directory('big'); $big->create();
            $handle = fopen($root.'/big/data','x+b'); ftruncate($handle,16*1024*1024); fclose($handle);
            $bigCopy = $big->copyTo(new StoragePath('big-copy'));
            same(16*1024*1024, $bigCopy->file('data')->metadata()->size);
            same(hash_file('sha256',$root.'/big/data'), hash_file('sha256',$root.'/big-copy/data'));
            $bigCopy->deleteRecursively(); $big->deleteRecursively();

            // Under contention even an unrelated tree mutation must not bypass the topology barrier.
            $lock = fopen($root, 'rb'); same(true, flock($lock, LOCK_SH|LOCK_NB));
            try {
                fails(MutationBusyException::class, static fn() => $source->copyTo(new StoragePath('blocked')));
                fails(MutationBusyException::class, static fn() => $source->moveTo(new StoragePath('blocked')));
                fails(MutationBusyException::class, static fn() => $source->deleteRecursively());
            } finally { fclose($lock); }
            same($expected, paths($source->getIterator()->withMode($recursive)));

            // Synced copies flush every file and directory before publication and the parent after.
            $synced = new WritableLocalFilesystem($root, $factory, publicationMode: FilePublicationMode::Synced);
            $treeTarget = $root.'/synced'; $treeSyncEvents = [];
            $synced->directory('source')->copyTo(new StoragePath('synced'));
            same([['file',false],['file',false],['file',false],['dir',false],['dir',false],['dir',false],['dir',true],['dir',true]], $treeSyncEvents);
            $storage->directory('synced')->deleteRecursively();
            foreach ([1, 4, 7, 8] as $failAt) {
                $treeSyncEvents = []; $treeSyncFailAt = $failAt;
                $failure = fails(PublicationSyncException::class, static fn() => $synced->directory('source')->copyTo(new StoragePath('synced')));
                same($failAt >= 7, $failure->published); same($failAt >= 7, $storage->directory('synced')->exists());
                same($failAt, count($treeSyncEvents));
                if ($failAt >= 7) { same("abc\0\xff", $storage->file('synced/data')->read()); $storage->directory('synced')->deleteRecursively(); }
                same(['.','..','source','source-sibling'], scandir($root));
            }
            $treeSyncFailAt = -1;

            // Failure after the first successful deletion is explicitly partial.
            $victim = $source->copyTo(new StoragePath('victim'));
            $treeDeleteCalls = 0; $treeDeleteFailAt = 1;
            fails(WriteException::class, static fn() => $victim->deleteRecursively());
            same(true, $victim->exists());
            $before = paths($victim->getIterator()->withMode($recursive));
            $treeDeleteCalls = 0; $treeDeleteFailAt = 2;
            $error = fails(PartialDirectoryDeletionException::class, static fn() => $victim->deleteRecursively());
            same(1, $error->removedEntries); same(true, $victim->path->isAncestorOf($error->failedPath));
            same(true, $victim->exists());
            $remaining = paths($victim->getIterator()->withMode($recursive));
            same(count($before) - 1, count($remaining)); same(true, in_array($error->failedPath->value,$remaining,true));
            unset($treeDeleteFailAt); $victim->deleteRecursively(); same(false, $victim->exists());

            $empty = $storage->directory('empty'); $empty->create();
            $emptyCopy = $empty->copyTo(new StoragePath('empty-copy')); same([], paths($emptyCopy));
            $emptyCopy->moveTo(new StoragePath('empty-moved'))->deleteRecursively(); $empty->deleteRecursively();
            // Rebase validates every future path, not merely the destination root.
            $long = $storage->directory('long'); $long->create(); $cursor = $long;
            for ($i=0; $i<15; ++$i) { $cursor = $cursor->directory(str_repeat('x', 240)); $cursor->create(); }
            $cursor->file(str_repeat('y', 200))->write('x');
            $dest = new StoragePath(str_repeat('z', 250));
            foreach (['copyTo','moveTo'] as $method) fails(InvalidPathException::class, static fn() => $long->$method($dest));
            same(false, $storage->directory($dest)->exists()); same('x', $cursor->file(str_repeat('y',200))->read());
            $long->deleteRecursively(); same(false, $long->exists());
            if (function_exists('posix_geteuid') && posix_geteuid() !== 0) {
                chmod($root.'/source/data',0000);
                try {
                    fails(\Componenta\Filesystem\Exception\ReadException::class, static fn() => $source->copyTo(new StoragePath('denied')));
                    same(false, $storage->directory('denied')->exists()); same(['.','..','source','source-sibling'], scandir($root));
                } finally { chmod($root.'/source/data',0600); }
            }
            $source->deleteRecursively(); same(false, $source->exists());
            $storage->file('source-sibling')->delete(); same(['.','..'], scandir($root)); rmdir($root); unlink($base.'/outside');
        }
        printf("PASS directory trees: %d checks (%d stream factory variants)\n", $checks, count($factories));
    } finally { removeTree($base); }
}
