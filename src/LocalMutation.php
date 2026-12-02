<?php

declare(strict_types=1);

namespace Componenta\Filesystem\Local;

use Componenta\Filesystem\{StoragePath, WriteMode};
use Componenta\Filesystem\Exception\{DirectoryNotEmptyException, EntryAlreadyExistsException, EntryNotFoundException, EntryTypeMismatchException, FilesystemExceptionInterface, InvalidOperationException, SizeLimitExceededException, WriteException};
use Componenta\Filesystem\Local\Exception\{InPlaceAppendException, MutationCleanupException, NamespaceSyncException, PartialDirectoryCreationException, PublicationSyncException};
use Componenta\Stdlib\ResourceStreamWriter;
use Componenta\Stdlib\Exception\{ResourceStreamWriteExceptionInterface, StreamExceptionInterface, StreamSizeLimitException};

/** @internal File mutations share the topology barrier; directory changes own it exclusively. */
final readonly class LocalMutation
{
    public function __construct(
        private LocalNamespace $namespace,
        private FilePublicationMode $publicationMode,
        private int $lockWaitMilliseconds,
        private ?int $maxTreeEntries,
        private TreeDeletionSyncMode $treeDeletionSyncMode,
        private FileMutationLockMode $fileMutationLockMode,
    ) {}

    /** @template T
     * @param callable(): T $operation
     * @return T
     */
    private function locked(callable $operation, StoragePath ...$filePaths): mixed
    {
        $locks = $this->namespace->lock($this->lockWaitMilliseconds, $filePaths, $this->fileMutationLockMode);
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

    /** @param iterable<string> $chunks */
    private function replace(StoragePath $path, iterable $chunks, WriteMode $mode): void
    {
        [$target, $entry] = $this->namespace->target($path);
        if ($entry !== null && ($entry['mode'] & 0170000) !== 0100000) throw new EntryTypeMismatchException('Cannot write a directory.');
        if ($entry !== null && $mode === WriteMode::Create) throw new EntryAlreadyExistsException('File already exists.');
        if ($entry === null && $mode === WriteMode::Replace) throw new EntryNotFoundException('File does not exist.');
        $this->stage($target, $chunks);
    }

    /** @param iterable<string> $chunks */
    private function stage(string $target, iterable $chunks): void
    {
        $directory = LocalStaging::pathFor($target);
        LocalStaging::create($directory);
        $temporary = $directory . '/' . LocalStaging::PAYLOAD;
        $handle = null;
        $created = false;
        $committed = false;
        $failure = null;
        try {
            $handle = @fopen($temporary, 'x+b');
            if ($handle === false) throw new WriteException('Cannot create staging file.');
            $created = true;
            if (!@chmod($temporary, 0600)) throw new WriteException('Cannot set private staging file permissions.');
            try {
                ResourceStreamWriter::writeChunks($handle, $chunks);
            } catch (StreamSizeLimitException $e) {
                throw new SizeLimitExceededException('Input stream exceeds byte limit.', previous: $e);
            } catch (StreamExceptionInterface $e) {
                throw new WriteException('Cannot consume input stream.', previous: $e);
            } catch (ResourceStreamWriteExceptionInterface $e) {
                throw new WriteException('Cannot write staged content.', previous: $e);
            } catch (\RuntimeException $e) {
                if ($e instanceof FilesystemExceptionInterface) throw $e;
                throw new WriteException('Cannot consume input stream.', previous: $e);
            }
            if (!@fflush($handle)) throw new WriteException('Cannot flush staged content.');
            if ($this->publicationMode === FilePublicationMode::Synced) LocalSync::resource($handle, false);
            if (!@fclose($handle)) throw new WriteException('Cannot close staged content.');
            $handle = null;
            if (!@rename($temporary, $target)) throw new WriteException('Cannot publish staged content.');
            $committed = true;
            if ($this->publicationMode === FilePublicationMode::Synced) LocalSync::directory($directory, true);
        } catch (\Throwable $e) {
            $failure = $e;
            throw $e;
        } finally {
            $cleanup = null;
            foreach ([
                static fn(): bool => !is_resource($handle) || @fclose($handle),
                static fn(): bool => !$created || $committed || @unlink($temporary),
            ] as $remove) {
                try {
                    if (!$remove()) throw new WriteException('Cannot clean staged file.');
                } catch (\Throwable $error) { $cleanup ??= $error; }
            }
            if ($cleanup !== null) throw new MutationCleanupException($committed, $failure, $cleanup);
            LocalStaging::finish($directory, $committed, $failure);
        }
        if ($this->publicationMode === FilePublicationMode::Synced) LocalSync::directory(dirname($target), true);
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
            if (!@rename($native, $target)) throw new WriteException('Cannot move local file.');
            if ($this->publicationMode === FilePublicationMode::Synced) {
                LocalSync::afterMove($this->namespace, $source, $destination, false);
            }
        }, $source, $destination);
    }

    public function recoverStaging(StoragePath $parent, string $name, int $maxEntries): bool
    {
        return $this->locked(fn() => (new LocalStagingRecovery($this->namespace))->recover($parent, $name, $maxEntries));
    }

    public function copyDirectory(StoragePath $source, StoragePath $destination): void
    {
        $this->locked(fn() => (new LocalTreeMutation($this->namespace, $this->publicationMode, $this->maxTreeEntries, $this->treeDeletionSyncMode))->copy($source, $destination));
    }

    public function moveDirectory(StoragePath $source, StoragePath $destination): void
    {
        $this->locked(fn() => (new LocalTreeMutation($this->namespace, $this->publicationMode, $this->maxTreeEntries, $this->treeDeletionSyncMode))->move($source, $destination));
    }

    public function deleteRecursively(StoragePath $path): void
    {
        $this->locked(fn() => (new LocalTreeMutation($this->namespace, $this->publicationMode, $this->maxTreeEntries, $this->treeDeletionSyncMode))->delete($path));
    }

    public function createDirectory(StoragePath $path, bool $recursive): void
    {
        $this->locked(function () use ($path, $recursive): void {
            $missing = [];
            $current = $path;
            while (($entry = $this->namespace->lookup($current)) === null) {
                $missing[] = $current;
                $current = $current->parent ?? throw new InvalidOperationException('Storage root is missing.');
                if (!$recursive) break;
            }
            $this->namespace->requireEntry($current, true);
            $created = 0;
            $total = count($missing);
            foreach (array_reverse($missing) as $child) {
                try {
                    [$target] = $this->namespace->target($child);
                    if (!@mkdir($target, 0700)) throw new WriteException('Cannot create local directory.');
                } catch (\Throwable $failure) {
                    if ($created === 0) throw $failure;
                    throw new PartialDirectoryCreationException($created, $child, $failure);
                }
                ++$created;
                if ($this->publicationMode === FilePublicationMode::Synced) {
                    $parent = $child->parent ?? throw new \LogicException('Cannot create the storage root.');
                    LocalSync::namespaceDirectory($this->namespace, $child, $created, $created === $total);
                    LocalSync::namespaceDirectory($this->namespace, $parent, $created, $created === $total);
                }
            }
        });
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
                if (!@rmdir($native)) throw new WriteException('Cannot delete local directory.');
            } elseif (!@unlink($native)) {
                throw new WriteException('Cannot delete local file.');
            }
            if ($this->publicationMode === FilePublicationMode::Synced) {
                $parent = $path->parent ?? throw new \LogicException('Cannot delete the storage root.');
                LocalSync::namespaceDirectory($this->namespace, $parent, 1, true);
            }
        }, ...($directory ? [] : [$path]));
    }
}
