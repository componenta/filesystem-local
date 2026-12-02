<?php

declare(strict_types=1);

use Componenta\Filesystem\{DirectoryTraversalMode, DirectoryTraversalOrder};
use Componenta\Filesystem\Local\LocalFilesystem;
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
    }
    printf("PASS bounded deep directory traversal: %d checks\n", $checks);
} finally { removeTree($root); }
