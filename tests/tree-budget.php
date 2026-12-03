<?php

declare(strict_types=1);

namespace Componenta\Filesystem\Local {
    // Record the native copy limit independently of the size preflight.
    // The syscall still reads and writes real descriptors.
    function stream_copy_to_stream($from,$to,?int $length=null,int $offset=0): int|false
    {
        $GLOBALS['treeCopyLengths'][]=$length;
        return $length===null
            ?\stream_copy_to_stream($from,$to)
            :\stream_copy_to_stream($from,$to,$length,$offset);
    }
}

namespace {
use Componenta\Filesystem\Exception\{SizeLimitExceededException, TraversalLimitExceededException};
use Componenta\Filesystem\Memory\MemoryFilesystem;
use Componenta\Filesystem\Local\WritableLocalFilesystem;
use Componenta\Filesystem\StoragePath;

require __DIR__.'/bootstrap.php';
$base = sys_get_temp_dir().'/componenta-tree-budget-'.bin2hex(random_bytes(12)); mkdir($base, 0700);
try {
    foreach ($factories as $factory) {
        fails(InvalidArgumentException::class, static fn() => new WritableLocalFilesystem($base, $factory, maxTreeEntries: 0));
        fails(InvalidArgumentException::class, static fn() => new WritableLocalFilesystem($base, $factory, maxTreeEntries: -1));
        fails(InvalidArgumentException::class, static fn() => new WritableLocalFilesystem($base, $factory, maxTreeBytes: -1));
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
        $treeCopyLengths=[];
        $copy = $exact->directory('source')->copyTo(new StoragePath('target'));
        same([null,null],$treeCopyLengths,'Unlimited copy uses native unbounded transfer.');
        same('zero', $copy->file('0')->read());
        same("binary\0", $copy->directory('sub')->file('data')->read());
        $moved = $copy->moveTo(new StoragePath('moved'));
        same(false, $copy->exists()); same(true, $moved->exists());
        $moved->deleteRecursively(); same(false, $moved->exists());
        // Total native copy budget includes data from every file, not just
        // the size of the largest file; a failed staged copy is invisible.
        $byteLimited = new WritableLocalFilesystem($base, $factory, maxTreeBytes: 10);
        same(10, $byteLimited->maxTreeBytes);
        fails(SizeLimitExceededException::class, static fn() => $byteLimited->directory('source')->copyTo(new StoragePath('byte-target')));
        same(false, $unlimited->directory('byte-target')->exists());
        same([], iterator_to_array($unlimited->stagingNames(), false));
        same('zero', $unlimited->file('source/0')->read());
        same("binary\0", $unlimited->file('source/sub/data')->read());
        $byteExact = new WritableLocalFilesystem($base, $factory, maxTreeBytes: 11);
        $treeCopyLengths=[];
        $byteCopy = $byteExact->directory('source')->copyTo(new StoragePath('byte-target'));
        same([11,7],$treeCopyLengths,'Each native copy is capped by the remaining byte budget.');
        same('zero', $byteCopy->file('0')->read());
        same("binary\0", $byteCopy->directory('sub')->file('data')->read());
        // Moves/deletes do not copy file contents and do not consume the byte budget.
        $zero = new WritableLocalFilesystem($base, $factory, maxTreeBytes: 0);
        $zero->directory('byte-target')->moveTo(new StoragePath('byte-moved'))->deleteRecursively();
        same(false, $unlimited->directory('byte-moved')->exists());
        $unlimited->directory('zero-tree')->create();
        $unlimited->file('zero-tree/empty')->write('');
        $treeCopyLengths=[];
        $zero->directory('zero-tree')->copyTo(new StoragePath('zero-copy'))->deleteRecursively();
        same([0],$treeCopyLengths,'Zero byte budget is passed to the actual copy.');
        $unlimited->directory('zero-tree')->deleteRecursively();

        // The configured ceiling also applies to portable imports and cannot
        // be relaxed by an explicit larger budget.
        $memory = new MemoryFilesystem($factory);
        $memory->directory('tree')->create();
        $memory->file('tree/a')->write('1234');
        $memory->file('tree/b')->write('5678901');
        foreach ([null, 100] as $requested) {
            fails(SizeLimitExceededException::class, static fn() => $byteLimited->directory('import')->importFrom($memory->directory('tree'), maxBytes: $requested));
            same(false, $unlimited->directory('import')->exists());
            same([], iterator_to_array($unlimited->stagingNames(), false));
        }
        fails(SizeLimitExceededException::class, static fn() => $byteExact->directory('import')->importFrom($memory->directory('tree'), maxBytes: 10));
        same(false, $unlimited->directory('import')->exists());
        $byteExact->directory('import')->importFrom($memory->directory('tree'), maxBytes: 11);
        same('1234', $unlimited->file('import/a')->read());
        same('5678901', $unlimited->file('import/b')->read());
        $unlimited->directory('import')->deleteRecursively();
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
}
