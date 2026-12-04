<?php

declare(strict_types=1);

namespace Componenta\Filesystem\Local;

use Componenta\Filesystem\{DirectoryInterface, StoragePath, WriteMode};
use Componenta\Filesystem\Exception\{DirectoryNotEmptyException, EntryAlreadyExistsException, EntryNotFoundException, EntryTypeMismatchException, InvalidOperationException, ReadException, SizeLimitExceededException, TraversalLimitExceededException, WriteException};
use Componenta\Filesystem\Local\Exception\{InPlaceAppendException, MutationBusyException, MutationCleanupException, NamespaceSyncException, PartialDirectoryCreationException, PartialFileCreationException, PreparedWriteBusyException, PublicationSyncException, TimestampUpdateException, UnsafeEntryException};
use Componenta\Stdlib\ResourceStreamWriter;

/** @internal Coordinates mutations through the configured root protocol. */
final readonly class LocalMutation
{
    public function __construct(
        private LocalNamespace $namespace,
        private FilePublicationMode $publicationMode,
        private int $lockWaitMilliseconds,
        private ?int $maxTreeEntries,
        private TreeDeletionSyncMode $treeDeletionSyncMode,
        private FileMutationLockMode $fileMutationLockMode,
        private ?int $maxTreeBytes = null,
    ) {}

    /** @template T
     * @param callable(): T $operation
     * @return T
     */
    private function locked(callable $operation, StoragePath ...$filePaths): mixed
    {
        return $this->underLocks($this->namespace->lock($this->lockWaitMilliseconds, array_values($filePaths), $this->fileMutationLockMode), $operation);
    }

    /** @template T
     * @param list<resource> $locks
     * @param callable(): T $operation
     * @return T
     */
    private function underLocks(array $locks, callable $operation): mixed
    {
        $failure = null;
        $completed = false;
        try {
            $result = $operation();
            $completed = true;
            return $result;
        } catch (\Throwable $e) {
            $failure = $e;
            throw $e;
        } finally {
            $committed = match (true) {
                $completed => true,
                $failure instanceof MutationCleanupException => $failure->committed,
                $failure instanceof PublicationSyncException => $failure->published,
                $failure instanceof NamespaceSyncException => $failure->completed ? true : null,
                $failure instanceof PreparedWriteBusyException => false,
                $failure instanceof PartialFileCreationException => $failure->completedFiles === 0 && $failure->failedFilePublished === false ? false : null,
                $failure instanceof TimestampUpdateException => $failure->confirmed ? true : null,
                default => null,
            };
            LocalNamespace::releaseLocks($locks, $committed, $failure);
        }
    }

    /** @param iterable<string> $chunks */
    public function write(StoragePath $path, iterable $chunks, WriteMode $mode): void
    {
        $this->locked(fn() => $this->replace($path, $chunks, $mode), $path);
    }

    /**
     * Create-only batch in a single existing directory. Materialize and
     * validate the bounded input before holding any namespace locks.
     * @param iterable<array{string,string}> $files
     */
    public function createFiles(StoragePath $directory, iterable $files, int $maxEntries, ?int $maxBytes): void
    {
        if ($maxEntries < 1 || ($maxBytes !== null && $maxBytes < 0)) {
            throw new \InvalidArgumentException('Invalid batch creation budget.');
        }
        // Packed columns retain input order without allocating a tuple
        // hash table per entry. The name index points into the path column.
        $paths = $nativePaths = $contents = [];
        $requested = [];
        $remaining = $maxBytes;
        foreach ($files as $item) {
            if (count($paths) >= $maxEntries) throw new TraversalLimitExceededException('File creation batch entry budget exceeded.');
            [$name, $content] = self::batchItem($item);
            $path = $directory->join($name);
            $native = $this->namespace->nativePath($path);
            $key = '/' . $name;
            if (isset($requested[$key])) throw new \InvalidArgumentException('Duplicate batch filename.');
            $requested[$key] = count($paths);
            if ($remaining !== null) {
                $size = strlen($content);
                if ($size > $remaining) throw new SizeLimitExceededException('File creation batch byte budget exceeded.');
                $remaining -= $size;
            }
            $paths[] = $path;
            $nativePaths[] = $native;
            $contents[] = $content;
        }
        if ($paths === []) return;

        // Exclusive directory/subtree admission prevents all cooperating
        // changes to the candidate names until the last publication finishes.
        $this->locked(function () use ($directory, $paths, $nativePaths, $contents, $requested): void {
            [$parent] = $this->namespace->requireEntry($directory, true);
            // One complete scan proves absence for every requested name. Do
            // not cache unrelated names or reuse this observation after unlock.
            foreach ($this->namespace->names($parent) as $name) {
                $index = $requested['/' . $name] ?? null;
                if ($index === null) continue;
                $occupied = $paths[$index];
                if ($this->namespace->lookup($occupied) === null) {
                    throw new ReadException('Batch destination changed during admission.');
                }
                throw new EntryAlreadyExistsException('Batch destination already exists: ' . $occupied->value);
            }
            $completed = 0;
            foreach ($paths as $index => $path) {
                $native = $nativePaths[$index];
                $content = $contents[$index];
                $staged = null;
                try {
                    $staged = new LocalStagedFile($native, $this->publicationMode);
                    $staged->write([$content]);
                } catch (\Throwable $failure) {
                    // A failed constructor cannot have published the file.
                    // Otherwise retain the actual staging state, rather than
                    // trying to infer it from the exception's concrete class.
                    throw new PartialFileCreationException($completed, $path, ($staged !== null && $staged->isPublished), $failure);
                }
                ++$completed;
            }
        }, ...$this->treePaths($directory));
    }

    /** @return array{string,string} */
    private static function batchItem(mixed $item): array
    {
        if (!is_array($item) || !array_is_list($item) || count($item) !== 2
            || !is_string($item[0]) || !is_string($item[1])) {
            throw new \InvalidArgumentException('Expected [filename, binary content] in file creation batch.');
        }
        return [$item[0], $item[1]];
    }

    /** @param iterable<string> $chunks */
    public function writePrepared(StoragePath $path, iterable $chunks, WriteMode $mode): void
    {
        $parent = $path->parent;
        // Legacy modes require exclusive root admission for a root child. Never
        // upgrade a held shared flock: doing so could create a protection gap.
        $hierarchical = $this->fileMutationLockMode === FileMutationLockMode::Hierarchical;
        if ($parent === null || ($parent->isRoot && !$hierarchical)) {
            $this->write($path, $chunks, $mode);
            return;
        }
        $this->underLocks($this->namespace->lockTopologyShared($this->lockWaitMilliseconds, $this->fileMutationLockMode), function () use ($path, $parent, $chunks, $mode, $hierarchical): void {
            $target = $this->namespace->nativePath($path);
            $this->namespace->requireEntry($parent, true);
            // In hierarchical mode the destination parent may be moved during
            // preparation. Keep the payload in the stable root, not in that
            // subtree, and resolve the destination again after admission.
            $stagingParent = $hierarchical ? $this->namespace->nativePath(new StoragePath()) : null;
            $this->stage($target, $chunks, $path, $mode, $stagingParent);
        });
    }

    /** @param iterable<string> $chunks */
    private function replace(StoragePath $path, iterable $chunks, WriteMode $mode): void
    {
        $this->stage($this->checkedTarget($path, $mode), $chunks);
    }

    private function checkedTarget(StoragePath $path, WriteMode $mode): string
    {
        [$target, $entry] = $this->namespace->target($path);
        if ($entry !== null && $mode === WriteMode::Create) throw new EntryAlreadyExistsException('Destination already exists.');
        if ($entry !== null && ($entry['mode'] & 0170000) !== 0100000) throw new EntryTypeMismatchException('Cannot write a directory.');
        if ($entry === null && $mode === WriteMode::Replace) throw new EntryNotFoundException('File does not exist.');
        return $target;
    }

    /** @param iterable<string> $chunks */
    private function stage(string $target, iterable $chunks, ?StoragePath $deferredPath = null, WriteMode $mode = WriteMode::Upsert, ?string $stagingParent = null): void
    {
        $staged = new LocalStagedFile($target, $this->publicationMode, $stagingParent);
        if ($deferredPath === null) {
            $staged->write($chunks);
            return;
        }
        $failure = null;
        try {
            $staged->prepare($chunks);
            // Root protection remains held continuously; the second shared root
            // acquisition is compatible and keeps the configured lock order.
            try {
                $locks = $this->namespace->lock($this->lockWaitMilliseconds, [$deferredPath], $this->fileMutationLockMode);
            } catch (MutationBusyException $e) {
                throw new PreparedWriteBusyException($e);
            }
            $this->underLocks($locks, function () use ($staged, $target, $deferredPath, $mode): void {
                if ($this->checkedTarget($deferredPath, $mode) !== $target) {
                    throw new UnsafeEntryException('Destination path changed during preparation.');
                }
                $staged->publish();
            });
        } catch (\Throwable $e) {
            $failure = $e;
            throw $e;
        } finally {
            $staged->finish($failure);
        }
    }

    public function append(WritableLocalFile $file, string $content, AppendMode $mode): void
    {
        $this->locked(function () use ($file, $content, $mode): void {
            if ($mode === AppendMode::InPlace) {
                $this->appendInPlace($file->path, $content);
                return;
            }
            $chunks = (function () use ($file, $content): \Generator {
                if ($file->exists()) yield from $file->readChunks(65536, null);
                yield $content;
            })();
            $this->replace($file->path, $chunks, WriteMode::Upsert);
        }, $file->path);
    }

    private function appendInPlace(StoragePath $path, string $content): void
    {
        [, $entry] = $this->namespace->target($path);
        if ($entry === null) {
            // A new file needs no in-place optimization; preserve private, atomic creation.
            $this->replace($path, [$content], WriteMode::Create);
            return;
        }
        if (($entry['mode'] & 0170000) !== 0100000) throw new EntryTypeMismatchException('Cannot append to a directory.');
        if ($content === '') return;
        [$handle, $originalSize] = $this->namespace->openAppend($path);
        $failure = null;
        $completed = false;
        try {
            ResourceStreamWriter::write($handle, $content);
            if (!@fflush($handle)) throw new WriteException('Cannot flush appended content.');
            $completed = true;
            if ($this->publicationMode === FilePublicationMode::Synced) LocalSync::resource($handle, true);
        } catch (\Throwable $e) {
            $failure = $completed ? $e : new InPlaceAppendException($originalSize, strlen($content), $e);
            throw $failure;
        } finally {
            LocalSync::close($handle, $completed ? true : null, $failure);
        }
    }

    public function copy(WritableLocalFile $source, StoragePath $destination): void
    {
        if ($source->path->equals($destination)) throw new InvalidOperationException('Cannot copy a file onto itself.');
        $this->locked(function () use ($source, $destination): void {
            $this->namespace->requireEntry($source->path, false);
            [$target, $existing] = $this->namespace->target($destination);
            if ($existing !== null) throw new EntryAlreadyExistsException('Destination already exists.');
            $this->stage($target, $source->readChunks(65536, null));
        }, $source->path, $destination);
    }

    public function moveFile(StoragePath $source, StoragePath $destination): void
    {
        if ($source->equals($destination)) throw new InvalidOperationException('Cannot move a file onto itself.');
        $this->locked(function () use ($source, $destination): void {
            [$native] = $this->namespace->requireEntry($source, false);
            [$target, $existing] = $this->namespace->target($destination);
            if ($existing !== null) throw new EntryAlreadyExistsException('Destination already exists.');
            $parents = $this->publicationMode === FilePublicationMode::Synced
                ? LocalSync::moveParents($source, $destination) : null;
            if (!@rename($native, $target)) throw new WriteException('Cannot move local file.');
            if ($parents !== null) {
                LocalSync::afterMove($this->namespace, $destination, $parents, false);
            }
        }, $source, $destination);
    }

    public function recoverStaging(StoragePath $parent, string $name, int $maxEntries): bool
    {
        return $this->locked(fn() => (new LocalStagingRecovery($this->namespace))->recover($parent, $name, $maxEntries));
    }

    public function importDirectory(DirectoryInterface $source, StoragePath $destination, ?int $maxEntries, ?int $maxBytes): void
    {
        $this->locked(fn() => (new LocalTreeMutation($this->namespace, $this->publicationMode, $this->maxTreeEntries, $this->treeDeletionSyncMode, $this->maxTreeBytes))->import($source, $destination, $maxEntries, $maxBytes), ...$this->treePaths($destination));
    }

    public function copyDirectory(StoragePath $source, StoragePath $destination): void
    {
        $this->locked(fn() => (new LocalTreeMutation($this->namespace, $this->publicationMode, $this->maxTreeEntries, $this->treeDeletionSyncMode, $this->maxTreeBytes))->copy($source, $destination), ...$this->treePaths($source, $destination));
    }

    public function moveDirectory(StoragePath $source, StoragePath $destination): void
    {
        $this->locked(fn() => (new LocalTreeMutation($this->namespace, $this->publicationMode, $this->maxTreeEntries, $this->treeDeletionSyncMode, $this->maxTreeBytes))->move($source, $destination), ...$this->treePaths($source, $destination));
    }

    public function deleteRecursively(StoragePath $path): void
    {
        $this->locked(fn() => (new LocalTreeMutation($this->namespace, $this->publicationMode, $this->maxTreeEntries, $this->treeDeletionSyncMode, $this->maxTreeBytes))->delete($path), ...$this->treePaths($path));
    }

    /** @return list<StoragePath> */
    private function treePaths(StoragePath ...$paths): array
    {
        return $this->fileMutationLockMode === FileMutationLockMode::Hierarchical ? array_values($paths) : [];
    }

    public function setTimestamps(StoragePath $path, bool $directory, \DateTimeImmutable $modifiedAt, \DateTimeImmutable $accessedAt): void
    {
        // Copy immutable inputs before lock admission; do not invoke subclass
        // methods during the mutation. Native PHP touch has second precision.
        $mtime = \DateTimeImmutable::createFromInterface($modifiedAt)->getTimestamp();
        $atime = \DateTimeImmutable::createFromInterface($accessedAt)->getTimestamp();
        $this->locked(
            fn() => LocalTimestampMutation::apply($this->namespace, $path, $directory, $mtime, $atime, $this->publicationMode),
            ...($directory ? $this->treePaths($path) : [$path]),
        );
    }

    public function createDirectoryExclusive(StoragePath $path): void
    {
        if ($path->isRoot) throw new InvalidOperationException('Cannot exclusively create the storage root.');
        $this->locked(function () use ($path): void {
            [$target, $existing] = $this->namespace->target($path);
            if ($existing !== null) throw new EntryAlreadyExistsException('Destination already exists.');
            $parent = $this->publicationMode === FilePublicationMode::Synced
                ? ($path->parent ?? throw new \LogicException('Cannot create the storage root.')) : null;
            if (!@mkdir($target, 0700)) throw new WriteException('Cannot exclusively create local directory.');
            if ($parent !== null) {
                LocalSync::namespaceDirectory($this->namespace, $path, 1, true);
                LocalSync::namespaceDirectory($this->namespace, $parent, 1, true);
            }
        }, ...$this->treePaths($path));
    }

    public function createDirectory(StoragePath $path, bool $recursive): void
    {
        // Recursive mkdir can create previously missing ancestors. Cover the
        // entire top-level branch, without a shared-to-exclusive lock upgrade.
        $lockPath = $recursive && !$path->isRoot ? new StoragePath(explode('/', $path->value, 2)[0]) : $path;
        $this->locked(function () use ($path, $recursive): void {
            $missing = [];
            $current = $path;
            while (($entry = $this->namespace->lookup($current)) === null) {
                $parent = $current->parent ?? throw new InvalidOperationException('Storage root is missing.');
                // Preserve the admitted parent for post-creation synchronization.
                $missing[] = [$current, $parent];
                $current = $parent;
                if (!$recursive) break;
            }
            $this->namespace->requireEntry($current, true);
            $created = 0;
            $total = count($missing);
            for ($i = $total - 1; $i >= 0; --$i) {
                [$child, $parent] = $missing[$i];
                try {
                    [$target] = $this->namespace->target($child);
                    if (!@mkdir($target, 0700)) throw new WriteException('Cannot create local directory.');
                } catch (\Throwable $failure) {
                    if ($created === 0) throw $failure;
                    throw new PartialDirectoryCreationException($created, $child, $failure);
                }
                ++$created;
                if ($this->publicationMode === FilePublicationMode::Synced) {
                    LocalSync::namespaceDirectory($this->namespace, $child, $created, $created === $total);
                    LocalSync::namespaceDirectory($this->namespace, $parent, $created, $created === $total);
                }
            }
        }, ...$this->treePaths($lockPath));
    }

    public function delete(StoragePath $path, bool $directory): void
    {
        if ($path->isRoot) throw new InvalidOperationException('Cannot delete storage root.');
        $this->locked(function () use ($path, $directory): void {
            if ($this->namespace->lookup($path) === null) return;
            [$native] = $this->namespace->requireEntry($path, $directory);
            if ($directory) {
                foreach ($this->namespace->names($native) as $name) {
                    throw new DirectoryNotEmptyException('Directory is not empty.');
                }
            }
            // Parent derivation can fail even for an already admitted handle
            // (e.g. changed PCRE limits). Resolve it before the native mutation,
            // but after the existing nonempty-directory check.
            $parent = $this->publicationMode === FilePublicationMode::Synced
                ? ($path->parent ?? throw new \LogicException('Cannot delete the storage root.')) : null;
            if ($directory) {
                if (!@rmdir($native)) throw new WriteException('Cannot delete local directory.');
            } elseif (!@unlink($native)) {
                throw new WriteException('Cannot delete local file.');
            }
            if ($parent !== null) {
                LocalSync::namespaceDirectory($this->namespace, $parent, 1, true);
            }
        }, ...($directory ? $this->treePaths($path) : [$path]));
    }
}
