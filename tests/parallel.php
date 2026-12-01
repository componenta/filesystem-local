<?php

declare(strict_types=1);

use Componenta\Filesystem\Local\Exception\MutationBusyException;
use Componenta\Filesystem\Local\WritableLocalFilesystem;
use Componenta\Filesystem\StoragePath;

require __DIR__.'/bootstrap.php';
if (!function_exists('proc_open')) throw new RuntimeException('Parallel contract requires proc_open.');
$base = sys_get_temp_dir().'/componenta-parallel-'.bin2hex(random_bytes(12));
mkdir($base, 0700);
try {
    foreach ($factories as $factory) {
        $fs = new WritableLocalFilesystem($base, $factory);
        $fs->directory('a/nested')->create(true);
        $fs->directory('b')->create();
        $fs->file('a/held')->write('old content');
        $fs->file('b/source')->write('source');
        $p = proc_open([PHP_BINARY, __DIR__.'/parallel-worker.php', $base, 'a/held'], [['pipe','r'],['pipe','w'],['pipe','w']], $pipes);
        if (!is_resource($p)) throw new RuntimeException('Cannot start writer.');
        $completed = false;
        try {
            stream_set_timeout($pipes[1], 5);
            same("ready\n", fgets($pipes[1]), 'Worker owns mutation locks');
            same('old content', $fs->file('a/held')->read());
            // The old global exclusive lock rejects this independent operation.
            $fs->file('b/other')->write('parallel');
            same('parallel', $fs->file('b/other')->read());
            // File operations do not change directory topology, even in nested directories.
            $fs->file('a/nested/independent')->write('nested');
            same('nested', $fs->file('a/nested/independent')->read());
            $fs->file('b/source')->copyTo(new StoragePath('b/copy'));
            same('source', $fs->file('b/copy')->read());
            // All writes in the same direct parent remain coordinated.
            fails(MutationBusyException::class, static fn() => $fs->file('a/held')->write('conflict'));
            fails(MutationBusyException::class, static fn() => $fs->file('a/other')->write('conflict'));
            fails(MutationBusyException::class, static fn() => $fs->file('a/held')->delete());
            fails(MutationBusyException::class, static fn() => $fs->file('a/held')->copyTo(new StoragePath('b/conflict')));
            fails(MutationBusyException::class, static fn() => $fs->file('b/source')->moveTo(new StoragePath('a/conflict')));
            same(false, $fs->file('b/conflict')->exists());
            same('source', $fs->file('b/source')->read());
            // Exclusive topology barrier: root-level and directory mutations remain serialized.
            fails(MutationBusyException::class, static fn() => $fs->file('root-file')->write('conflict'));
            fails(MutationBusyException::class, static fn() => $fs->directory('new')->create());
            fails(MutationBusyException::class, static fn() => $fs->directory('a')->delete());
            $input = $factory->createStream('blocked');
            try {
                $waiting = new WritableLocalFilesystem($base, $factory, lockWaitMilliseconds: 20);
                $start = hrtime(true);
                fails(MutationBusyException::class, static fn() => $waiting->file('a/held')->writeStream($input));
                same(true, hrtime(true)-$start >= 20_000_000);
                same(0, $input->tell());
            } finally { $input->close(); }
            fwrite($pipes[0], "go\n"); fflush($pipes[0]);
            same("written\n", fgets($pipes[1]));
            $completed = true;
        } finally {
            foreach ($pipes as $pipe) fclose($pipe);
            if (!$completed) proc_terminate($p);
            $exit = proc_close($p);
            if ($completed) same(0, $exit);
        }
        same('new content', $fs->file('a/held')->read());
        // If a second parent lock fails, release the previously acquired parent and root.
        clearstatcache(true);
        $a = stat($base.'/a'); $b = stat($base.'/b');
        [$low, $high] = $a['ino'] < $b['ino'] ? ['a', 'b'] : ['b', 'a'];
        $fs->file($low.'/cross')->write('cross');
        $external = fopen($base.'/'.$high, 'rb');
        same(true, flock($external, LOCK_EX|LOCK_NB));
        try {
            fails(MutationBusyException::class, static fn() => $fs->file($low.'/cross')->copyTo(new StoragePath($high.'/cross')));
            $fs->file($low.'/after-failure')->write('released');
            same('released', $fs->file($low.'/after-failure')->read());
            same(false, $fs->file($high.'/cross')->exists());
            // A failed attempt must release even its shared root lock.
            $fs->file('root-after-failure')->write('released');
            same('released', $fs->file('root-after-failure')->read());
        } finally { fclose($external); }
        $fs->file($low.'/cross')->copyTo(new StoragePath($high.'/cross'));
        same('cross', $fs->file($high.'/cross')->read());
        $fs->file($high.'/cross')->moveTo(new StoragePath($low.'/moved'));
        same('cross', $fs->file($low.'/moved')->read());
        same(false, $fs->file($high.'/cross')->exists());
        // Same-parent move must not self-deadlock by acquiring the same inode twice.
        $fs->file($low.'/moved')->moveTo(new StoragePath($low.'/renamed'));
        same('cross', $fs->file($low.'/renamed')->read());
        // An absent parent still permits idempotent file deletion.
        $fs->file('a/missing/file')->delete();
        // No persistent lock files or temporary directories remain.
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($base, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST) as $entry) {
            same(false, str_starts_with($entry->getFilename(), '.componenta-'));
        }
        foreach (scandir($base) as $name) if ($name !== '.' && $name !== '..') removeTree($base.'/'.$name);
    }
    printf("PASS parallel mutations: %d checks (%d stream factory variants)\n", $checks, count($factories));
} finally { removeTree($base); }
