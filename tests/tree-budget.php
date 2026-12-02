<?php

declare(strict_types=1);

use Componenta\Filesystem\Exception\TraversalLimitExceededException;
use Componenta\Filesystem\Local\WritableLocalFilesystem;
use Componenta\Filesystem\StoragePath;

require __DIR__.'/bootstrap.php';
$base = sys_get_temp_dir().'/componenta-tree-budget-'.bin2hex(random_bytes(12)); mkdir($base, 0700);
try {
    foreach ($factories as $factory) {
        fails(InvalidArgumentException::class, static fn() => new WritableLocalFilesystem($base, $factory, maxTreeEntries: 0));
        fails(InvalidArgumentException::class, static fn() => new WritableLocalFilesystem($base, $factory, maxTreeEntries: -1));
        $unlimited = new WritableLocalFilesystem($base, $factory);
        $unlimited->directory('source/sub')->create(true);
        $unlimited->file('source/0')->write('zero');
        $unlimited->file('source/sub/data')->write("binary\0");
        $limited = new WritableLocalFilesystem($base, $factory, maxTreeEntries: 3);
        same(3, $limited->maxTreeEntries);
        foreach (['copyTo', 'moveTo'] as $method) {
            fails(TraversalLimitExceededException::class, static fn() => $limited->directory('source')->$method(new StoragePath('target')));
            same(false, $unlimited->directory('target')->exists());
            same([], iterator_to_array($unlimited->stagingNames(), false));
        }
        fails(TraversalLimitExceededException::class, static fn() => $limited->directory('source')->deleteRecursively());
        same('zero', $unlimited->file('source/0')->read());
        same("binary\0", $unlimited->file('source/sub/data')->read());
        $exact = new WritableLocalFilesystem($base, $factory, maxTreeEntries: 4);
        $copy = $exact->directory('source')->copyTo(new StoragePath('target'));
        same('zero', $copy->file('0')->read());
        same("binary\0", $copy->directory('sub')->file('data')->read());
        $moved = $copy->moveTo(new StoragePath('moved'));
        same(false, $copy->exists()); same(true, $moved->exists());
        $moved->deleteRecursively(); same(false, $moved->exists());
        $one = new WritableLocalFilesystem($base, $factory, maxTreeEntries: 1);
        $one->directory('empty')->create();
        $one->directory('empty')->copyTo(new StoragePath('empty-copy'))->deleteRecursively();
        $one->directory('empty')->deleteRecursively();
        $one->directory('missing')->deleteRecursively();
        same(false, $one->directory('empty')->exists());
        // Ordinary file operations and mkdir are not tree-plan operations.
        $one->file('source/0')->write('changed'); same('changed', $one->file('source/0')->read());
        $unlimited->directory('source')->deleteRecursively();
        same(['.', '..'], scandir($base));
    }
    printf("PASS tree budget: %d checks (%d stream factory variants)\n", $checks, count($factories));
} finally { removeTree($base); }
