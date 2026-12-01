<?php

declare(strict_types=1);

namespace Componenta\Filesystem\Local {
    function stream_copy_to_stream($from, $to): int|false
    {
        if ($GLOBALS['phase'] === 'tree-before') {
            fwrite($to, 'partial');
            echo "ready\n";
            fflush(STDOUT);
            fgets(STDIN);
        }
        return \stream_copy_to_stream($from, $to);
    }

    function rename(string $from, string $to): bool
    {
        $ok = \rename($from, $to);
        if ($ok && $GLOBALS['pauseAfterPublish']) {
            echo "ready\n";
            fflush(STDOUT);
            fgets(STDIN);
        }
        return $ok;
    }
}

namespace {
    use Componenta\Filesystem\Local\Tests\NativeStream;
    use Componenta\Filesystem\Local\WritableLocalFilesystem;
    use Componenta\Filesystem\StoragePath;

    require __DIR__.'/bootstrap.php';
    $phase = $argv[2];
    $pauseAfterPublish = in_array($phase, ['after', 'tree'], true);
    $storage = new WritableLocalFilesystem($argv[1], $factories[0]);
    if ($phase === 'tree' || $phase === 'tree-before') {
        $storage->directory('source')->copyTo(new StoragePath('a/tree'));
        exit(0);
    }
    $resource = fopen('php://temp', 'w+b');
    fwrite($resource, 'new content'); rewind($resource);
    $input = new class($resource) extends NativeStream {
        private bool $started = false;
        public function read(int $length): string
        {
            if (!$this->started && !$GLOBALS['pauseAfterPublish']) {
                $this->started = true;
                echo "ready\n"; fflush(STDOUT); fgets(STDIN);
            }
            return parent::read($length);
        }
    };
    try { $storage->file('a/file')->writeStream($input); }
    finally { $input->close(); }
}
