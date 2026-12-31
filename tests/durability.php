<?php

declare(strict_types=1);

namespace Componenta\Filesystem\Local {
    // Scoped to this isolated test process. Successful calls reach the native syscall.
    function fopen(string $filename, string $mode, bool $useIncludePath=false, $context=null)
    {
        // A successful file sync precedes reopening the staging directory.
        if ($mode==='rb' && count($GLOBALS['syncEvents'])===1 && is_dir($filename)) {
            if (($GLOBALS['directoryOpen'] ?? null)==='refuse') return false;
            if (($GLOBALS['directoryOpen'] ?? null)==='throw') throw $GLOBALS['syncFailure'];
        }
        return \fopen($filename,$mode,$useIncludePath,$context);
    }

    function fsync($stream): bool
    {
        $index = count($GLOBALS['syncEvents']);
        $stat = fstat($stream);
        $GLOBALS['syncEvents'][] = [($stat['mode'] & 0170000) === 0040000 ? 'directory' : 'file', is_file($GLOBALS['syncTarget']) ? file_get_contents($GLOBALS['syncTarget']) : null];
        if ($index===($GLOBALS['throwAt'] ?? null)) throw $GLOBALS['syncFailure'];
        return $index === $GLOBALS['syncFailAt'] ? false : \fsync($stream);
    }
}

namespace {
    use Componenta\Filesystem\Local\{FilePublicationMode, WritableLocalFilesystem};
    use Componenta\Filesystem\Local\Exception\PublicationSyncException;
    use Componenta\Filesystem\{StoragePath, WriteMode};

    require __DIR__.'/bootstrap.php';
    $base = sys_get_temp_dir().'/componenta-sync-'.bin2hex(random_bytes(12));
    mkdir($base, 0700);
    try {
        $syncTarget = $base.'/file';
        foreach ($factories as $factory) {
            $syncEvents = []; $syncFailAt = -1;
            $atomic = new WritableLocalFilesystem($base, $factory);
            $atomic->file('file')->write('old');
            same([], $syncEvents, 'Default mode does not request fsync');
            $storage = new WritableLocalFilesystem($base, $factory, publicationMode: FilePublicationMode::Synced);
            $file = $storage->file('file');
            $file->writeWithMode('new', WriteMode::Replace);
            same([['file','old'], ['directory','new'], ['directory','new']], $syncEvents);
            same('new', $file->read()); same(['.','..','file'], scandir($base));
            foreach ([0,1,2] as $failAt) {
                $atomic->file('file')->write('before');
                $syncEvents = []; $syncFailAt = $failAt;
                $error = fails(PublicationSyncException::class, static fn() => $file->write('after'));
                same($failAt !== 0, $error->published);
                same($failAt === 0 ? 'before' : 'after', $file->read());
                same(['.','..','file'], scandir($base));
                same($failAt + 1, count($syncEvents));
            }
            $syncFailAt = -1;
            foreach ([[0,null,false],[1,null,true],[null,'throw',true],[null,'refuse',true]] as [$index,$open,$published]) {
                $atomic->file('file')->write('before');
                $syncEvents = [];
                $syncFailure = new RuntimeException('Injected sync failure');
                $throwAt = $index;
                $directoryOpen = $open;
                try {
                    $error = fails(PublicationSyncException::class, static fn() => $file->write('after'));
                } finally {
                    $throwAt = $directoryOpen = null;
                }
                same($published, $error->published);
                same($open==='refuse' ? null : $syncFailure, $error->getPrevious());
                same($published ? 'after' : 'before', $file->read());
                same(['.','..','file'], scandir($base));
            }
            $atomic->file('file')->write('after');
            $syncEvents = [];
            $file->append('!'); same('after!', $file->read()); same(3, count($syncEvents));
            $syncEvents = []; $file->copyTo(new StoragePath('copy')); same('after!', $storage->file('copy')->read()); same(3,count($syncEvents));
            // Same-parent rename and deletion each synchronize the parent once.
            $syncEvents = []; $storage->file('copy')->moveTo(new StoragePath('moved')); $storage->file('moved')->delete(); same([['directory','after!'], ['directory','after!']], $syncEvents);
            $atomic->file('file')->delete();
            $syncEvents = []; $file->writeWithMode('created', WriteMode::Create);
            same([['file',null], ['directory','created'], ['directory','created']], $syncEvents);
            same('created', $file->read()); same(['.','..','file'], scandir($base));
            $atomic->file('file')->delete();
        }
        printf("PASS publication sync: %d checks (%d stream factory variants)\n", $checks, count($factories));
    } finally { removeTree($base); }
}
