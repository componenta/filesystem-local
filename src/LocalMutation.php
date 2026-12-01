<?php

declare(strict_types=1);

namespace Componenta\Filesystem\Local;

use Componenta\Filesystem\{StoragePath, WriteMode};
use Componenta\Filesystem\Exception\{DirectoryNotEmptyException, EntryAlreadyExistsException, EntryNotFoundException, EntryTypeMismatchException, FilesystemExceptionInterface, InvalidOperationException, SizeLimitExceededException, WriteException};
use Componenta\Filesystem\Local\Exception\{MutationCleanupException, PublicationSyncException};
use Componenta\Stdlib\ResourceStreamWriter;
use Componenta\Stdlib\Exception\{ResourceStreamWriteExceptionInterface, StreamExceptionInterface, StreamSizeLimitException};

/** @internal File mutations share the topology barrier; directory changes own it exclusively. */
final readonly class LocalMutation
{
    public function __construct(
        private LocalNamespace $namespace,
        private FilePublicationMode $publicationMode,
        private int $lockWaitMilliseconds,
    ) {}

    /** @param callable(): void $operation */
    private function locked(callable $operation, StoragePath ...$filePaths): void
    {
        $locks = $this->namespace->lock($this->lockWaitMilliseconds, $filePaths);
        $failure = null;
        $completed = false;
        try {
            $operation();
            $completed = true;
        } catch (\Throwable $e) {
            $failure = $e;
            throw $e;
        } finally {
            $committed = match (true) {
                $completed => true,
                $failure instanceof MutationCleanupException => $failure->committed,
                $failure instanceof PublicationSyncException => $failure->published,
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
        $directory = dirname($target) . '/' . LocalNamespace::STAGING_PREFIX . bin2hex(random_bytes(16));
        if (!@mkdir($directory, 0700)) throw new WriteException('Cannot create private staging directory.');
        $temporary = $directory . '/data';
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
            if ($this->publicationMode === FilePublicationMode::Synced) $this->syncResource($handle, false);
            if (!@fclose($handle)) throw new WriteException('Cannot close staged content.');
            $handle = null;
            if (!@rename($temporary, $target)) throw new WriteException('Cannot publish staged content.');
            $committed = true;
            if ($this->publicationMode === FilePublicationMode::Synced) $this->syncDirectory($directory);
        } catch (\Throwable $e) {
            $failure = $e;
            throw $e;
        } finally {
            $ok = true;
            if (is_resource($handle) && !@fclose($handle)) $ok = false;
            if ($created && !$committed && !@unlink($temporary)) $ok = false;
            if (!@rmdir($directory)) $ok = false;
            if (!$ok) throw new MutationCleanupException($committed, $failure);
        }
        if ($this->publicationMode === FilePublicationMode::Synced) $this->syncDirectory(dirname($target));
    }

    /** @param resource $handle */
    private function syncResource($handle, bool $published): void
    {
        try {
            $synced = @fsync($handle);
        } catch (\Throwable $failure) {
            throw new PublicationSyncException($published, $failure);
        }
        if (!$synced) throw new PublicationSyncException($published);
    }

    /** Synchronize a directory after publication, preserving its failure if close also fails. */
    private function syncDirectory(string $path): void
    {
        try {
            $handle = @fopen($path, 'rb');
        } catch (\Throwable $failure) {
            throw new PublicationSyncException(true, $failure);
        }
        if ($handle === false) throw new PublicationSyncException(true);
        $failure = null;
        try {
            $this->syncResource($handle, true);
        } catch (\Throwable $e) {
            $failure = $e;
            throw $e;
        } finally {
            if (!@fclose($handle)) throw new MutationCleanupException(true, $failure);
        }
    }

    public function append(WritableLocalFile $file, string $content): void
    {
        $this->locked(function () use ($file, $content): void {
            $chunks = (function () use ($file, $content): \Generator {
                if ($file->exists()) yield from $file->readChunks(65536, null);
                yield $content;
            })();
            $this->replace($file->path, $chunks, WriteMode::Upsert);
        }, $file->path);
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
        }, $source, $destination);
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
            foreach (array_reverse($missing) as $child) {
                [$target] = $this->namespace->target($child);
                if (!@mkdir($target, 0700)) throw new WriteException('Cannot create local directory.');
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
        }, ...($directory ? [] : [$path]));
    }
}
