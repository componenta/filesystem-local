<?php

declare(strict_types=1);

namespace Componenta\Filesystem\Local;

use Componenta\Filesystem\{StoragePath, WritableFilesystemInterface};
use Psr\Http\Message\StreamFactoryInterface;

use function in_array;
use function str_starts_with;

final class WritableLocalFilesystem extends LocalFilesystem implements WritableFilesystemInterface
{
    public WritableLocalDirectory $root { get => $this->directory(); }
    private readonly LocalMutation $mutation;

    public function __construct(
        string $root,
        StreamFactoryInterface $streams,
        public readonly FilePublicationMode $publicationMode = FilePublicationMode::Atomic,
        public readonly int $lockWaitMilliseconds = 0,
        public readonly ?int $maxTreeEntries = null,
        public readonly TreeDeletionSyncMode $treeDeletionSyncMode = TreeDeletionSyncMode::PerEntry,
        public readonly FileMutationLockMode $fileMutationLockMode = FileMutationLockMode::PerDirectory,
        int $maxBufferedDirectoryNames = 65536,
        public readonly ?int $maxTreeBytes = null,
    ) {
        if ($lockWaitMilliseconds < 0 || $lockWaitMilliseconds > intdiv(PHP_INT_MAX, 1000000)) {
            throw new \InvalidArgumentException('Invalid lock wait budget.');
        }
        if ($maxTreeEntries !== null && $maxTreeEntries < 1) {
            throw new \InvalidArgumentException('Tree entry budget must be positive.');
        }
        if ($maxTreeBytes !== null && $maxTreeBytes < 0) {
            throw new \InvalidArgumentException('Tree byte budget must be nonnegative.');
        }
        if ($publicationMode === FilePublicationMode::Synced && !function_exists('fsync')) {
            throw new \InvalidArgumentException('Native fsync is unavailable.');
        }
        parent::__construct($root, $streams, $maxBufferedDirectoryNames);
        if ($fileMutationLockMode === FileMutationLockMode::PerDirectory) {
            $this->namespace->validateWriterProtocol($fileMutationLockMode);
        } else {
            $this->namespace->initializeFileLocks($lockWaitMilliseconds, $fileMutationLockMode);
        }
        $this->mutation = new LocalMutation($this->namespace, $publicationMode, $lockWaitMilliseconds, $maxTreeEntries, $treeDeletionSyncMode, $fileMutationLockMode, $maxTreeBytes);
    }

    /** @return iterable<string> Reserved names in one directory, including active and unverified entries. */
    public function stagingNames(StoragePath|string $parent = ''): iterable
    {
        $path = is_string($parent) ? new StoragePath($parent) : $parent;
        [$native] = $this->namespace->requireEntry($path, true);
        foreach ($this->namespace->names($native) as $name) {
            if ($path->isRoot && in_array($name, [LocalFileLocks::NAME, LocalFileLocks::HIERARCHICAL_NAME], true)) continue;
            if (str_starts_with($name, LocalNamespace::STAGING_PREFIX)) yield $name;
        }
    }

    /** Explicitly remove one verified inactive staging container; false if absent. */
    public function recoverStaging(StoragePath|string $parent, string $name, int $maxEntries = 10000): bool
    {
        return $this->mutation->recoverStaging(is_string($parent) ? new StoragePath($parent) : $parent, $name, $maxEntries);
    }

    public function file(StoragePath|string $path): WritableLocalFile
    {
        return new WritableLocalFile($this, $this->namespace, is_string($path) ? new StoragePath($path) : $path, $this->streams, $this->mutation);
    }

    public function directory(StoragePath|string $path = ''): WritableLocalDirectory
    {
        return new WritableLocalDirectory($this, $this->namespace, is_string($path) ? new StoragePath($path) : $path, $this->mutation);
    }
}
