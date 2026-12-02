<?php

declare(strict_types=1);

use Componenta\Filesystem\Local\Tests\NativeStream;
use Componenta\Filesystem\Local\{FileMutationLockMode, WritableLocalFilesystem};

require __DIR__.'/bootstrap.php';
$storage = new WritableLocalFilesystem($argv[1], $factories[0], fileMutationLockMode: ($argv[3] ?? '') === 'striped' ? FileMutationLockMode::Striped : FileMutationLockMode::PerDirectory);
$resource = fopen('php://temp', 'w+b');
fwrite($resource, 'new content');
rewind($resource);
$input = new class($resource) extends NativeStream {
    private bool $started = false;

    public function read(int $length): string
    {
        if (!$this->started) {
            $this->started = true;
            // Signal only after mutation admission, while staging owns its locks.
            echo "ready\n";
            fflush(STDOUT);
            if (fgets(STDIN) !== "go\n") throw new RuntimeException('Unexpected worker signal.');
        }
        return parent::read($length);
    }
};
try {
    $storage->file($argv[2])->writeStream($input);
    echo "written\n";
    fflush(STDOUT);
} finally { $input->close(); }
