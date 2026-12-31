<?php

declare(strict_types=1);

namespace Componenta\Filesystem\Local;

use Componenta\Clock\{Deadline, NativeSleeper, SleeperInterface};
use Componenta\Filesystem\{DirectoryMetadata, FileMetadata, StoragePath};
use Componenta\Filesystem\Exception\{EntryNotFoundException, EntryTypeMismatchException, InvalidPathException, ReadException, TraversalLimitExceededException, WriteException};
use Componenta\Filesystem\Local\Exception\{MutationBusyException, MutationCleanupException, ReadCleanupException, UnsafeEntryException};

use function min;
use function str_contains;
use function str_starts_with;

/** @internal Trusted Linux namespace. Not a security sandbox against concurrent hostile renames. */
final class LocalNamespace
{
    public const string STAGING_PREFIX = '.componenta-tmp-';
    private const int MASK = 0170000;
    private const int DIRECTORY = 0040000;
    private const int FILE = 0100000;
    private readonly string $root;
    private readonly int $device;
    private readonly int $inode;
    private const int MAX_OPEN_CHILD_LISTINGS = 16;
    private int $activeChildListings = 0;
    private int $bufferedDirectoryNames = 0;

    public function __construct(
        string $root,
        private readonly int $maxBufferedDirectoryNames = 65536,
        private readonly SleeperInterface $sleeper = new NativeSleeper(),
    ) {
        if ($maxBufferedDirectoryNames < 0) throw new \InvalidArgumentException('Directory name buffer budget must be nonnegative.');
        if (PHP_OS_FAMILY !== 'Linux') throw new \InvalidArgumentException('Local adapter currently supports Linux only.');
        if (!str_starts_with($root, '/') || str_contains($root, "\0")) throw new InvalidPathException('An absolute Linux root is required.');
        clearstatcache(true);
        $canonical = realpath($root);
        if ($canonical === false || $canonical === '/') throw new InvalidPathException('Root must be an existing dedicated directory.');
        $stat = @lstat($canonical);
        if ($stat === false || self::kind($stat) !== self::DIRECTORY) throw new InvalidPathException('Root must be a directory.');
        $this->root = $canonical;
        $this->device = $stat['dev'];
        $this->inode = $stat['ino'];
    }

    /** @param array<string|int, int> $stat */
    private static function kind(array $stat): int { return $stat['mode'] & self::MASK; }

    /**
     * @param array<string|int, int> $a
     * @param array<string|int, int> $b
     */
    private static function sameEntry(array $a, array $b): bool { return $a['dev'] === $b['dev'] && $a['ino'] === $b['ino']; }

    /** @return array<string|int, int> */
    private function rootStat(): array
    {
        clearstatcache(true);
        $stat = @lstat($this->root);
        if ($stat === false || self::kind($stat) !== self::DIRECTORY || $stat['dev'] !== $this->device || $stat['ino'] !== $this->inode || realpath($this->root) !== $this->root) {
            throw new UnsafeEntryException('Configured storage root disappeared or changed identity.');
        }
        return $stat;
    }

    /** Validate a logical address without requiring it to exist. */
    public function nativePath(StoragePath $path): string
    {
        if ($path->isRoot) return $this->root;
        $native = $this->root;
        if (strlen($native) + 1 + strlen($path->value) > 4095) throw new InvalidPathException('Native path exceeds Linux pathname limit.');
        $segments = explode('/', $path->value);
        foreach ($segments as $segment) {
            if (strlen($segment) > 255 || str_starts_with($segment, self::STAGING_PREFIX)) {
                throw new InvalidPathException('Unsupported native path component.');
            }
        }
        return $native . '/' . $path->value;
    }

    /**
     * Validate every native component before access. If lstat fails, prove absence by
     * enumerating the already verified parent rather than masking permission or I/O errors.
     * @return array{string, array<string|int, int>}|null
     */
    public function lookup(StoragePath $path): ?array
    {
        $stat = $this->rootStat();
        $native = $this->root;
        if ($path->isRoot) return [$native, $stat];
        $this->nativePath($path);
        $segments = explode('/', $path->value);
        foreach ($segments as $segment) {
            if (self::kind($stat) !== self::DIRECTORY) return null;
            $parent = $native;
            $native .= '/' . $segment;
            clearstatcache(true, $native);
            $stat = @lstat($native);
            if ($stat === false) {
                if (!$this->containsNativeName($parent, $segment)) return null;
                // A cooperating writer may have published the name between
                // lstat and enumeration. Retry once, then apply exactly the
                // same device, kind and link-count validation as on first hit.
                clearstatcache(true, $native);
                $stat = @lstat($native);
                if ($stat === false) throw new ReadException('Cannot inspect an existing native entry.');
            }
            if ($stat['dev'] !== $this->device) throw new UnsafeEntryException('Cross-device entries are not supported.');
            $kind = self::kind($stat);
            if ($kind !== self::DIRECTORY && $kind !== self::FILE) throw new UnsafeEntryException('Symbolic links and special filesystem entries are not supported.');
            // Avoid exposing files that already have multiple native names.
            if ($kind === self::FILE && $stat['nlink'] !== 1) throw new UnsafeEntryException('Hard-linked files are not supported.');
        }
        return [$native, $stat];
    }

    /** @return array{string, array<string|int, int>} */
    public function requireEntry(StoragePath $path, bool $directory): array
    {
        $entry = $this->lookup($path);
        if ($entry === null) throw new EntryNotFoundException('Storage entry does not exist.');
        if (self::kind($entry[1]) !== ($directory ? self::DIRECTORY : self::FILE)) throw new EntryTypeMismatchException('Unexpected storage entry kind.');
        return $entry;
    }

    public function exists(StoragePath $path, bool $directory): bool
    {
        $entry = $this->lookup($path);
        return $entry !== null && self::kind($entry[1]) === ($directory ? self::DIRECTORY : self::FILE);
    }

    /** @return array{string, array<string|int, int>|null} */
    public function target(StoragePath $path): array
    {
        $parent = $path->parent ?? throw new \Componenta\Filesystem\Exception\InvalidOperationException('Cannot mutate storage root.');
        $entry = $this->lookup($path);
        [$directory] = $this->requireEntry($parent, true);
        return [$directory . '/' . $path->basename, $entry[1] ?? null];
    }

    private static function lockDeadline(int $waitMilliseconds): ?Deadline
    {
        if ($waitMilliseconds === 0) return null;
        if (PHP_INT_SIZE < 8) throw new WriteException('Monotonic nanosecond clock is unavailable.');

        try {
            return Deadline::after($waitMilliseconds * 1_000_000);
        } catch (\RuntimeException $failure) {
            throw new WriteException('Monotonic nanosecond clock is unavailable.', 0, $failure);
        }
    }

    private function waitForLock(Deadline $deadline): void
    {
        try {
            $remaining = $deadline->remainingNanoseconds();
            if ($remaining > 0) {
                // Round up the last fraction of a microsecond and recheck after an interrupted wait.
                $this->sleeper->sleepMicroseconds(intdiv((int) min($remaining, 1_000_000) - 1, 1_000) + 1);
                if (!$deadline->isExpired()) return;
            }
        } catch (\RuntimeException $failure) {
            throw new WriteException('Cannot wait for a mutation lock.', 0, $failure);
        }

        throw new MutationBusyException('Local mutation lock wait expired.');
    }

    /** Configuration check at construction: never adopt an incompatible root protocol. */
    public function validateWriterProtocol(FileMutationLockMode $mode): void
    {
        $this->rootStat();
        if ($mode !== FileMutationLockMode::Hierarchical
            && LocalFileLocks::inspect($this, $this->root, $this->device, true) !== null) {
            throw new UnsafeEntryException('This root requires the hierarchical mutation protocol.');
        }
    }

    /** Provision a permanent, bounded pool. Only the first constructor needs exclusive root admission. */
    public function initializeFileLocks(int $waitMilliseconds, FileMutationLockMode $mode): void
    {
        $hierarchical = $mode === FileMutationLockMode::Hierarchical;
        $this->validateWriterProtocol($mode);
        if (LocalFileLocks::inspect($this, $this->root, $this->device, $hierarchical) !== null) return;
        // Provisioning is an administrative, exclusive-root operation. A mode
        // migration still requires stopping every writer of previous revisions.
        $locks = $this->lockRoot($waitMilliseconds, LOCK_EX);
        $failure = null;
        $completed = false;
        try {
            $this->validateWriterProtocol($mode);
            if (LocalFileLocks::inspect($this, $this->root, $this->device, $hierarchical) === null) {
                if ($hierarchical) {
                    // A distinct protocol must not be silently enabled on an
                    // existing populated root (potentially with old writers).
                    foreach ($this->names($this->root) as $name) {
                        throw new \Componenta\Filesystem\Exception\InvalidOperationException('Provision hierarchical coordination on an empty, quiescent root.');
                    }
                }
                LocalFileLocks::create($this->root, $hierarchical);
            }
            $completed = true;
        } catch (\Throwable $e) {
            $failure = $e;
            throw $e;
        } finally {
            self::releaseLocks($locks, $completed ? true : ($failure instanceof MutationCleanupException ? $failure->committed : null), $failure);
        }
    }

    /** @return list<resource> Shared root barrier without destination locks. */
    public function lockTopologyShared(int $waitMilliseconds, FileMutationLockMode $mode): array
    {
        return $this->lockRoot($waitMilliseconds, LOCK_SH, $mode);
    }

    /** @return list<resource> */
    private function lockRoot(int $waitMilliseconds, int $lockMode, ?FileMutationLockMode $protocol = null): array
    {
        if ($waitMilliseconds < 0 || $waitMilliseconds > intdiv(PHP_INT_MAX, 1000000)) {
            throw new \InvalidArgumentException('Invalid lock wait budget.');
        }
        $deadline = self::lockDeadline($waitMilliseconds);
        $locks = [];
        try {
            $this->lockNative($this->root, $this->rootStat(), $lockMode, $deadline, $locks);
            $this->rootStat();
            if ($protocol !== null) $this->assertWriterProtocol($protocol);
            return $locks;
        } catch (\Throwable $failure) {
            self::releaseLocks($locks, false, $failure);
            throw $failure;
        }
    }

    /**
     * Check the persisted protocol under the root lock. For legacy roots, the
     * constructor has already checked absence; this positive check also detects
     * a normally visible marker provisioned after construction. Live protocol
     * migration and native modification of the pool are not supported.
     * @return array{string, array<string|int,int>}|null
     */
    private function assertWriterProtocol(FileMutationLockMode $mode): ?array
    {
        if ($mode === FileMutationLockMode::Hierarchical) {
            return LocalFileLocks::inspect($this, $this->root, $this->device, true)
                ?? throw new UnsafeEntryException('Initialized hierarchical lock pool is missing.');
        }
        $marker = $this->root . '/' . LocalFileLocks::HIERARCHICAL_NAME;
        clearstatcache(true, $marker);
        if (@lstat($marker) !== false) {
            throw new UnsafeEntryException('This root requires the hierarchical mutation protocol.');
        }
        return null;
    }

    /**
     * An empty path set requests the exclusive root barrier. File mutations
     * share the root barrier and lock their existing direct parents (exclusive
     * in the default mode, shared plus exclusive stripes in Striped mode),
     * except when a direct parent is the root itself (exclusive root fallback).
     * Hierarchical mode instead locks logical prefixes under a shared root;
     * each requested path is exclusive, its proper ancestors shared.
     * @param list<StoragePath> $filePaths
     * @return list<resource>
     */
    public function lock(int $waitMilliseconds = 0, array $filePaths = [], FileMutationLockMode $fileMode = FileMutationLockMode::PerDirectory): array
    {
        if ($waitMilliseconds < 0 || $waitMilliseconds > intdiv(PHP_INT_MAX, 1000000)) {
            throw new \InvalidArgumentException('Invalid lock wait budget.');
        }
        $hierarchical = $fileMode === FileMutationLockMode::Hierarchical;
        $parents = [];
        $exclusive = $filePaths === [];
        foreach ($filePaths as $path) {
            if ($hierarchical) {
                $this->nativePath($path);
                if ($path->isRoot) $exclusive = true;
                continue;
            }
            $parent = $path->parent;
            if ($parent === null || $parent->isRoot) {
                $exclusive = true;
                break;
            }
            $parents[] = $parent;
        }
        $deadline = self::lockDeadline($waitMilliseconds);
        $locks = [];
        try {
            $root = $this->rootStat();
            $this->lockNative($this->root, $root, $exclusive ? LOCK_EX : LOCK_SH, $deadline, $locks);
            $this->rootStat();
            $hierarchyPool = $this->assertWriterProtocol($fileMode);
            if ($exclusive) return $locks;

            if ($hierarchical) {
                if ($hierarchyPool === null) throw new UnsafeEntryException('Hierarchical lock pool is missing.');
                // Resolve only the logical prefixes, not native entries: even
                // missing paths have stable locks, and topology can change on
                // unrelated branches while this root barrier is held.
                foreach (LocalFileLocks::hierarchy($filePaths) as $slot => $mode) {
                    [$native, $stat] = LocalFileLocks::entry($hierarchyPool, $slot);
                    $this->lockNative($native, $stat, $mode, $deadline, $locks, true);
                }
                $this->rootStat();
                return $locks;
            }

            // Directory topology cannot change under the shared root barrier.
            // File operations cannot create, remove, or rename a directory.
            // Missing/non-directory parents cannot become directories until the
            // barrier is released. Let the actual operation handle those paths.
            $directories = [];
            foreach ($parents as $parent) {
                $entry = $this->lookup($parent);
                if ($entry === null || self::kind($entry[1]) !== self::DIRECTORY) continue;
                if (self::sameEntry($entry[1], $root)) throw new UnsafeEntryException('Unexpected alias of the storage root.');
                // All entries have the same device as the root. Deduplicate
                // by inode (not path spelling) and acquire in stable order.
                $directories[$entry[1]['ino']] = $entry;
            }
            uksort($directories, static fn(int $a, int $b): int => $a <=> $b);
            $striped = $fileMode === FileMutationLockMode::Striped;
            foreach ($directories as [$native, $stat]) {
                $this->lockNative($native, $stat, $striped ? LOCK_SH : LOCK_EX, $deadline, $locks);
            }
            if ($striped) {
                $pool = LocalFileLocks::inspect($this, $this->root, $this->device)
                    ?? throw new UnsafeEntryException('Initialized file lock pool is missing.');
                // Equal stripe names imply the same inode. Use an invariant
                // ordering independent of the source/destination order.
                $slots = [];
                foreach ($filePaths as $path) $slots[LocalFileLocks::stripe($path)] = true;
                ksort($slots, SORT_STRING);
                foreach ($slots as $slot => $_) {
                    [$native, $stat] = LocalFileLocks::entry($pool, $slot);
                    $this->lockNative($native, $stat, LOCK_EX, $deadline, $locks, true);
                }
            }
            $this->rootStat();
            return $locks;
        } catch (\Throwable $failure) {
            self::releaseLocks($locks, false, $failure);
            throw $failure;
        }
    }

    /**
     * @param array<string|int, int> $before
     * @param list<resource> $locks
     */
    private function lockNative(string $native, array $before, int $mode, ?Deadline $deadline, array &$locks, bool $stripe = false): void
    {
        $operation = match ($mode) {
            LOCK_SH => LOCK_SH | LOCK_NB,
            LOCK_EX => LOCK_EX | LOCK_NB,
            default => throw new \LogicException('Invalid native mutation lock mode.'),
        };
        $handle = @fopen($native, 'rb');
        if ($handle === false) throw new WriteException('Cannot open mutation lock resource.');
        // Register immediately, even if descriptor validation or acquisition fails.
        $locks[] = $handle;
        $actual = fstat($handle);
        if ($actual === false || !self::matchesLock($before, $actual, $stripe)) {
            throw new UnsafeEntryException('Lock resource identity changed during acquisition.');
        }
        while (true) {
            $wouldBlock = 0;
            if (@flock($handle, $operation, $wouldBlock)) break;
            if ($wouldBlock !== 1) throw new WriteException('Cannot acquire mutation lock.');
            if ($deadline === null) throw new MutationBusyException('Another local mutation owns a conflicting lock.');
            $this->waitForLock($deadline);
        }
        clearstatcache(true, $native);
        $after = @lstat($native);
        if ($after === false || !self::matchesLock($actual, $after, $stripe)) {
            throw new UnsafeEntryException('Lock resource identity changed while acquiring lock.');
        }
    }

    /**
     * @param array<string|int, int> $before
     * @param array<string|int, int> $after
     */
    private static function matchesLock(array $before, array $after, bool $stripe): bool
    {
        if (!self::sameEntry($before, $after)) return false;
        if (!$stripe) return self::kind($after) === self::DIRECTORY;
        return ($after['mode'] & 0177777) === 0100600 && $after['nlink'] === 1
            && $after['size'] === 0 && $after['uid'] === $before['uid'];
    }

    /** @param list<resource> $locks */
    public static function releaseLocks(array $locks, ?bool $committed, ?\Throwable $failure): void
    {
        $cleanup = null;
        foreach (array_reverse($locks) as $lock) {
            try {
                if (!@fclose($lock)) throw new WriteException('Cannot close mutation lock.');
            } catch (\Throwable $error) {
                // Never skip the remaining locks, including the root barrier.
                $cleanup ??= $error;
            }
        }
        if ($cleanup !== null) throw new MutationCleanupException($committed, $failure, $cleanup);
    }

    public function directoryMetadata(StoragePath $path): DirectoryMetadata
    {
        [, $stat] = $this->requireEntry($path, true);
        return new DirectoryMetadata(
            modifiedAt: new \DateTimeImmutable('@' . $stat['mtime']),
            accessedAt: new \DateTimeImmutable('@' . $stat['atime']),
        );
    }

    public function fileMetadata(StoragePath $path): FileMetadata
    {
        [, $stat] = $this->requireEntry($path, false);
        // Linux ctime is inode status change time, not creation time.
        return new FileMetadata(
            $stat['size'],
            modifiedAt: new \DateTimeImmutable('@' . $stat['mtime']),
            accessedAt: new \DateTimeImmutable('@' . $stat['atime']),
        );
    }

    /** @return resource Fresh binary read-only handle; caller owns it. */
    public function open(StoragePath $path)
    {
        [$native, $before] = $this->requireEntry($path, false);
        $handle = @fopen($native, 'rb');
        if ($handle === false) throw new ReadException('Unable to open local file.');
        try {
            $actual = fstat($handle);
            [, $after] = $this->requireEntry($path, false);
            if ($actual === false || self::kind($actual) !== self::FILE || $actual['nlink'] !== 1 || !self::sameEntry($before, $actual) || !self::sameEntry($after, $actual)) {
                throw new UnsafeEntryException('Native file identity changed during open.');
            }
        } catch (\Throwable $e) {
            try {
                self::closeReadHandle($handle);
            } catch (\Throwable $cleanup) {
                throw new ReadCleanupException($cleanup, $e);
            }
            throw $e;
        }
        return $handle;
    }

    /** @param resource $handle */
    public static function closeReadHandle($handle): void
    {
        if (!@fclose($handle)) throw new ReadException('Cannot close native read descriptor.');
    }

    /** @return array{resource, int} Verified existing file in native append mode, original byte size. */
    public function openAppend(StoragePath $path): array
    {
        [$native, $before] = $this->requireEntry($path, false);
        $handle = @fopen($native, 'ab');
        if ($handle === false) throw new WriteException('Unable to open local file for append.');
        try {
            $actual = fstat($handle);
            [, $after] = $this->requireEntry($path, false);
            if ($actual === false || self::kind($actual) !== self::FILE || $actual['nlink'] !== 1
                || !self::sameEntry($before, $actual) || !self::sameEntry($after, $actual)) {
                throw new UnsafeEntryException('Native file identity changed during append open.');
            }
            return [$handle, $actual['size']];
        } catch (\Throwable $failure) {
            LocalSync::close($handle, false, $failure);
            throw $failure;
        }
    }

    /**
     * Negative lookup must prove absence, not merely trust a failed lstat.
     * No values escape this loop, so one scoped warning handler is sufficient
     * for the complete scan; no per-entry generator or handler churn.
     */
    public function containsNativeName(string $parent, string $expected): bool
    {
        $handle = @opendir($parent);
        if ($handle === false) throw new ReadException('Unable to enumerate native directory.');
        try {
            set_error_handler(static function (int $severity, string $message): never {
                throw new ReadException('Native directory enumeration failed.');
            }, E_WARNING);
            try {
                while (($name = readdir($handle)) !== false) {
                    if ($name === $expected) return true;
                }
                return false;
            } finally {
                restore_error_handler();
            }
        } finally {
            closedir($handle);
        }
    }

    /** @return \Generator<int, string> */
    public function names(string $native): \Generator
    {
        $handle = @opendir($native);
        if ($handle === false) throw new ReadException('Unable to enumerate native directory.');
        try {
            // Do not suppress errors from readdir. PHP's false result denotes EOF;
            // convert diagnostics to explicit failures even without an application handler.
            $onWarning = static function (int $severity, string $message): never { throw new ReadException('Native directory enumeration failed.'); };
            while (true) {
                set_error_handler($onWarning, E_WARNING);
                try { $name = readdir($handle); } finally { restore_error_handler(); }
                if ($name === false) break;
                if ($name !== '.' && $name !== '..') yield $name;
            }
        } finally { closedir($handle); }
    }

    /**
     * Keep shallow listings lazy, but stop retaining descriptors once a deep
     * DFS (or several interleaved traversals) reaches the per-namespace budget.
     * Beyond it, snapshot only direct native names, not entry handles or stats.
     * @return \Generator<int, string>
     */
    private function childNames(string $native): \Generator
    {
        if ($this->activeChildListings >= self::MAX_OPEN_CHILD_LISTINGS) {
            $names = [];
            $reserved = 0;
            try {
                foreach ($this->names($native) as $name) {
                    // Hidden staging/lock infrastructure is never emitted.
                    if (str_starts_with($name, self::STAGING_PREFIX)) continue;
                    if ($this->bufferedDirectoryNames >= $this->maxBufferedDirectoryNames) {
                        throw new TraversalLimitExceededException('Local directory name buffer budget exceeded.');
                    }
                    $names[] = $name;
                    ++$this->bufferedDirectoryNames;
                    ++$reserved;
                }
                yield from $names;
            } finally {
                // A failed snapshot or an abandoned suspended traversal must
                // release exactly its own reservation, even when interleaved.
                $this->bufferedDirectoryNames -= $reserved;
            }
            return;
        }

        ++$this->activeChildListings;
        try {
            yield from $this->names($native);
        } finally {
            --$this->activeChildListings;
        }
    }

    /** @return \Generator<int, array{StoragePath, bool}> */
    public function children(StoragePath $path): \Generator
    {
        [$native] = $this->requireEntry($path, true);
        foreach ($this->childNames($native) as $name) {
            if (str_starts_with($name, self::STAGING_PREFIX)) continue;
            $child = $path->join($name);
            $entry = $this->lookup($child);
            if ($entry === null) continue; // An entry may disappear between listing and inspection.
            yield [$child, self::kind($entry[1]) === self::DIRECTORY];
        }
    }
}
