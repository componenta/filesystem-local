<?php

declare(strict_types=1);

use Componenta\Filesystem\Exception\{EntryAlreadyExistsException, EntryNotFoundException};
use Componenta\Filesystem\Local\{FileMutationLockMode, StreamWriteMode, WritableLocalFilesystem};
use Componenta\Filesystem\Local\Exception\PreparedWriteBusyException;
use Componenta\Filesystem\Local\Tests\NativeStream;
use Componenta\Filesystem\WriteMode;

require __DIR__.'/bootstrap.php';
$storage = new WritableLocalFilesystem($argv[1], $factories[0], fileMutationLockMode: $argv[3] === 'striped' ? FileMutationLockMode::Striped : FileMutationLockMode::PerDirectory);
$mode = match ($argv[4]) {
    'create' => WriteMode::Create,
    'replace' => WriteMode::Replace,
    'upsert' => WriteMode::Upsert,
};
$resource = fopen('php://temp', 'w+b');
fwrite($resource, 'prepared-content'); rewind($resource);
$input = new class($resource) extends NativeStream {
    private bool $started = false;
    public function read(int $length): string
    {
        if (!$this->started) {
            $this->started = true;
            echo "ready\n"; fflush(STDOUT);
            if (fgets(STDIN) !== "go\n") throw new RuntimeException('Unexpected prepared worker signal.');
        }
        return parent::read($length);
    }
};
try {
    try {
        $storage->file($argv[2])->writeStream($input, streamMode: StreamWriteMode::Prepared, writeMode: $mode);
        $outcome = 'written';
    } catch (EntryAlreadyExistsException) { $outcome = 'exists'; }
    catch (EntryNotFoundException) { $outcome = 'missing'; }
    catch (PreparedWriteBusyException) { $outcome = 'late-busy'; }
    echo $outcome, ':', $input->tell(), ':', (int) $input->isReadable(), "\n"; fflush(STDOUT);
} finally { $input->close(); }
