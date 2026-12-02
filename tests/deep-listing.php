<?php

declare(strict_types=1);

use Componenta\Filesystem\{DirectoryTraversalMode, DirectoryTraversalOrder};
use Componenta\Filesystem\Local\{LocalFilesystem, WritableLocalFilesystem};
use Componenta\Filesystem\Exception\TraversalLimitExceededException;
use Componenta\Filesystem\Local\Exception\UnsafeEntryException;

require __DIR__.'/bootstrap.php';
$root = sys_get_temp_dir().'/componenta-deep-listing-'.bin2hex(random_bytes(12));
mkdir($root, 0700);
try {
    $expected = [];
    $relative = '';
    for ($i = 0; $i < 80; ++$i) {
        $relative .= ($relative === '' ? '' : '/').'d';
        mkdir($root.'/'.$relative, 0700);
        $expected[] = $relative;
    }
    file_put_contents($root.'/'.$relative.'/file', 'x');
    $expected[] = $relative.'/file';
    $fdCount = static function (): int {
        $entries = scandir('/proc/self/fd');
        if ($entries === false) throw new RuntimeException('Cannot inspect Linux file descriptors.');
        return count($entries);
    };
    foreach ($factories as $factory) {
        $fs = new LocalFilesystem($root, $factory);
        $iterator = $fs->root->getIterator()->withMode(DirectoryTraversalMode::Recursive);
        $baseline = $fdCount();
        foreach ([DirectoryTraversalOrder::DepthFirst, DirectoryTraversalOrder::BreadthFirst] as $order) {
            $actual = [];
            foreach ($iterator->withOrder($order) as $entry) {
                $actual[] = $entry->path->value;
                if ($fdCount() > $baseline + 16) throw new RuntimeException('Retained directory descriptor budget exceeded.');
            }
            same($expected, $actual);
            same($baseline, $fdCount());
        }
        // Abandon a deep suspended traversal, then verify every descriptor is released.
        $pending = $iterator->getIterator();
        $pending->rewind();
        for ($i = 0; $i < 60; ++$i) $pending->next();
        same($expected[60], $pending->current()->path->value);
        unset($pending);
        same($baseline, $fdCount());
        same([$expected[0]], paths($iterator->withLimit(1)));
        same($baseline, $fdCount());
        // Snapshotting names must not bypass native admission of each candidate.
        symlink($root, $root.'/'.$relative.'/unsafe');
        try {
            fails(UnsafeEntryException::class, static fn() => paths($iterator));
            same($baseline, $fdCount());
        } finally { unlink($root.'/'.$relative.'/unsafe'); }

        // Force overflow by retaining sixteen independent native cursors.
        // The extra snapshots must share one reservation budget rather than
        // each getting its own full-sized allocation.
        $limited = new LocalFilesystem($root, $factory, maxBufferedDirectoryNames: 3);
        same(3, $limited->maxBufferedDirectoryNames);
        fails(InvalidArgumentException::class, static fn()=>new LocalFilesystem($root,$factory,maxBufferedDirectoryNames:-1));
        fails(InvalidArgumentException::class, static fn()=>new WritableLocalFilesystem($root,$factory,maxBufferedDirectoryNames:-1));
        $writable = new WritableLocalFilesystem($root, $factory, maxBufferedDirectoryNames: 3);
        same(3, $writable->maxBufferedDirectoryNames);
        unset($writable);
        $holders = [];
        for ($i = 0; $i < 16; ++$i) {
            $holder = $limited->root->getIterator()->getIterator();
            $holder->rewind();
            same(true, $holder->valid());
            $holders[] = $holder;
        }
        unset($holder);
        same($baseline+16, $fdCount());
        mkdir($root.'/spill-a');mkdir($root.'/spill-b');mkdir($root.'/spill-c');mkdir($root.'/spill-empty');
        file_put_contents($root.'/spill-a/one','1');file_put_contents($root.'/spill-a/two','2');
        file_put_contents($root.'/spill-b/one','1');file_put_contents($root.'/spill-b/two','2');
        file_put_contents($root.'/spill-c/one','1');file_put_contents($root.'/spill-c/two','2');file_put_contents($root.'/spill-c/three','3');
        mkdir($root.'/spill-a/.componenta-tmp-hidden');
        try {
            $first = $limited->directory('spill-a')->getIterator()->getIterator();
            $first->rewind();
            same(true,$first->valid());
            same($baseline+16,$fdCount());
            fails(TraversalLimitExceededException::class,static fn()=>paths($limited->directory('spill-b')));
            same($baseline+16,$fdCount());
            // A failed second allocation must not leak its partial reservation.
            unset($first);
            same(['spill-b/one','spill-b/two'],paths($limited->directory('spill-b')));
            same(['spill-c/one','spill-c/three','spill-c/two'],paths($limited->directory('spill-c')));
            same([],paths($limited->directory('spill-empty')));
            // Zero means no buffered names, not no ordinary enumeration.
            $zero = new LocalFilesystem($root,$factory,maxBufferedDirectoryNames:0);
            same(['spill-a/one','spill-a/two'],paths($zero->directory('spill-a')));
            $zeroHolders=[];
            for($i=0;$i<16;++$i) {
                $g=$zero->directory('spill-a')->getIterator()->getIterator();
                $g->rewind();$zeroHolders[]=$g;
            }
            unset($g);
            try {
                fails(TraversalLimitExceededException::class,static fn()=>paths($zero->directory('spill-a')));
                same([],paths($zero->directory('spill-empty')));
            } finally {unset($zeroHolders);}
        } finally {
            unset($first,$holders);
            foreach(['spill-a','spill-b','spill-c','spill-empty'] as $name) removeTree($root.'/'.$name);
        }
        same($baseline,$fdCount());
        same([$expected[0]],paths($limited->root->getIterator()->withMode(DirectoryTraversalMode::Recursive)->withMaxDepth(1)));
    }
    printf("PASS bounded deep directory traversal: %d checks\n", $checks);
} finally { removeTree($root); }
