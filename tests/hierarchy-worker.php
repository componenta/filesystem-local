<?php

declare(strict_types=1);

namespace Componenta\Filesystem\Local {
    function stream_copy_to_stream($from, $to): int|false
    {
        if (!$GLOBALS['copyPaused']) {
            $GLOBALS['copyPaused'] = true;
            echo "ready\n"; fflush(STDOUT);
            if (fgets(STDIN) !== "go\n") throw new \RuntimeException('Unexpected copy worker signal.');
        }
        return \stream_copy_to_stream($from, $to);
    }
}

namespace {
    use Componenta\Filesystem\Exception\{EntryAlreadyExistsException, EntryNotFoundException, EntryTypeMismatchException};
    use Componenta\Filesystem\Local\{FileMutationLockMode, StreamWriteMode, WritableLocalFilesystem};
    use Componenta\Filesystem\Local\Exception\PreparedWriteBusyException;
    use Componenta\Filesystem\Local\Tests\NativeStream;
    use Componenta\Filesystem\{StoragePath, WriteMode};

    require __DIR__.'/bootstrap.php';
    $storage = new WritableLocalFilesystem($argv[1], $factories[0], fileMutationLockMode: FileMutationLockMode::Hierarchical);
    if ($argv[2] === 'copy') {
        $copyPaused = false;
        $storage->directory($argv[3])->copyTo(new StoragePath($argv[4]));
        echo "copied\n"; fflush(STDOUT);
        exit(0);
    }
    $resource = fopen('php://temp', 'w+b');
    fwrite($resource, 'new content'); rewind($resource);
    $input = new class($resource) extends NativeStream {
        private bool $started = false;
        public function read(int $length): string
        {
            if (!$this->started) {
                $this->started = true;
                echo "ready\n"; fflush(STDOUT);
                if (fgets(STDIN) !== "go\n") throw new RuntimeException('Unexpected writer signal.');
            }
            return parent::read($length);
        }
    };
    try {
        $streamMode = $argv[2] === 'prepared' ? StreamWriteMode::Prepared : StreamWriteMode::Locked;
        $mode = match ($argv[4] ?? '') {
            'create' => WriteMode::Create,
            'replace' => WriteMode::Replace,
            default => WriteMode::Upsert,
        };
        try {
            $storage->file($argv[3])->writeStream($input, streamMode: $streamMode, writeMode: $mode);
            $outcome = 'written';
        } catch (EntryAlreadyExistsException) { $outcome = 'exists'; }
        catch (EntryNotFoundException) { $outcome = 'missing'; }
        catch (EntryTypeMismatchException) { $outcome = 'wrong-kind'; }
        catch (PreparedWriteBusyException) { $outcome = 'late-busy'; }
        echo $outcome, ':', $input->tell(), ':', (int) $input->isReadable(), "\n"; fflush(STDOUT);
    } finally { $input->close(); }
}
