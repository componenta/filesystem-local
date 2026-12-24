<?php

declare(strict_types=1);

namespace Componenta\Clock {
    function hrtime(bool $asNumber = false): array|int|float|false
    {
        return $asNumber && isset($GLOBALS['lockScenario']) ? $GLOBALS['lockScenario']['time'] : \hrtime($asNumber);
    }

    function time_nanosleep(int $seconds, int $nanoseconds): array|bool
    {
        $microseconds = $seconds * 1_000_000 + intdiv($nanoseconds, 1_000);
        if (isset($GLOBALS['lockScenario'])) $GLOBALS['lockScenario']['time'] += $microseconds * 1000;
        else return \time_nanosleep($seconds, $nanoseconds);
        return true;
    }
}

namespace Componenta\Filesystem\Local {
    // These shims affect only this isolated test process. Native handles and
    // successful flock/fclose calls are real; elapsed time and faults are controlled.
    function flock($handle, int $operation, &$wouldBlock = null): bool
    {
        if (isset($GLOBALS['lockScenario'])) {
            $scenario = &$GLOBALS['lockScenario'];
            $inode = fstat($handle)['ino'];
            $scenario['attempts'][] = [$inode, $operation, $scenario['time']];
            if ($scenario['time'] < ($scenario['blockedUntil'][$inode] ?? 0)) {
                $wouldBlock = 1;
                return false;
            }
        }
        return \flock($handle, $operation, $wouldBlock);
    }

    function fclose($handle): bool
    {
        if (isset($GLOBALS['lockScenario'])) {
            $scenario = &$GLOBALS['lockScenario'];
            $stat = fstat($handle);
            if ($stat !== false && ($stat['mode'] & 0170000) === 0040000) {
                $scenario['closed'][] = $stat['ino'];
                // Close for real, then report a synthetic cleanup failure.
                if ($scenario['failClose'] === $stat['ino']) {
                    \fclose($handle);
                    return false;
                }
            }
        }
        return \fclose($handle);
    }
}

namespace {
    use Componenta\Filesystem\Exception\WriteException;
    use Componenta\Filesystem\Local\Exception\{MutationBusyException, MutationCleanupException};
    use Componenta\Filesystem\Local\WritableLocalFilesystem;
    use Componenta\Filesystem\StoragePath;

    require __DIR__.'/bootstrap.php';
    $base = sys_get_temp_dir().'/componenta-lock-contract-'.bin2hex(random_bytes(12));
    mkdir($base, 0700);
    try {
        foreach ($factories as $factory) {
            $fs = new WritableLocalFilesystem($base, $factory, lockWaitMilliseconds: 5);
            $fs->directory('a')->create(); $fs->directory('b')->create();
            clearstatcache(true);
            $root = stat($base)['ino']; $a = stat($base.'/a')['ino']; $b = stat($base.'/b')['ino'];
            [$low, $high] = $a < $b ? ['a', 'b'] : ['b', 'a'];
            [$lo, $hi] = [min($a, $b), max($a, $b)];
            $source = $fs->file($high.'/source'); $source->write('data');
            // Root consumes three of the five milliseconds; the first parent is
            // acquired; the second remains contended. The budget must not reset.
            $lockScenario = ['time'=>0, 'blockedUntil'=>[$root=>3_000_000, $hi=>PHP_INT_MAX], 'attempts'=>[], 'closed'=>[], 'failClose'=>null];
            fails(MutationBusyException::class, static fn() => $source->moveTo(new StoragePath($low.'/destination')));
            same(5_000_000, $lockScenario['time']);
            same([
                [$root, LOCK_SH|LOCK_NB, 0], [$root, LOCK_SH|LOCK_NB, 1_000_000],
                [$root, LOCK_SH|LOCK_NB, 2_000_000], [$root, LOCK_SH|LOCK_NB, 3_000_000],
                [$lo, LOCK_EX|LOCK_NB, 3_000_000], [$hi, LOCK_EX|LOCK_NB, 3_000_000],
                [$hi, LOCK_EX|LOCK_NB, 4_000_000],
            ], $lockScenario['attempts']);
            same([$hi, $lo, $root], $lockScenario['closed']);
            unset($lockScenario);
            same('data', $source->read()); same(false, $fs->file($low.'/destination')->exists());

            // Cleanup failure while acquiring the second parent must retain both
            // causes and still release every other descriptor in reverse order.
            $lockScenario = ['time'=>0, 'blockedUntil'=>[$hi=>PHP_INT_MAX], 'attempts'=>[], 'closed'=>[], 'failClose'=>$hi];
            $error = fails(MutationCleanupException::class, static fn() => $source->moveTo(new StoragePath($low.'/destination')));
            same(false, $error->committed);
            same(true, $error->operationFailure instanceof MutationBusyException);
            same(true, $error->cleanupFailure instanceof WriteException);
            same([$hi, $lo, $root], $lockScenario['closed']);
            unset($lockScenario);

            // Successful mutation followed by cleanup failure must be marked
            // committed, not safe to retry as if no change occurred.
            $lockScenario = ['time'=>0, 'blockedUntil'=>[], 'attempts'=>[], 'closed'=>[], 'failClose'=>$hi];
            $error = fails(MutationCleanupException::class, static fn() => $source->moveTo(new StoragePath($low.'/destination')));
            same(true, $error->committed); same(null, $error->operationFailure);
            same(true, $error->cleanupFailure instanceof WriteException);
            same([[$root,LOCK_SH|LOCK_NB,0],[$lo,LOCK_EX|LOCK_NB,0],[$hi,LOCK_EX|LOCK_NB,0]], $lockScenario['attempts']);
            same([$hi, $lo, $root], $lockScenario['closed']);
            unset($lockScenario);
            same(false, $source->exists()); same('data', $fs->file($low.'/destination')->read());
            // Root and parent locks are actually available after cleanup.
            $fs->file('root')->write('ok'); $fs->file($high.'/after')->write('ok');
            same('ok', $fs->file('root')->read()); same('ok', $fs->file($high.'/after')->read());
            foreach (scandir($base) as $name) if ($name !== '.' && $name !== '..') removeTree($base.'/'.$name);
        }
        printf("PASS mutation lock contract: %d checks (%d stream factory variants)\n", $checks, count($factories));
    } finally { unset($lockScenario); removeTree($base); }
}
