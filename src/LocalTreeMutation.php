<?php

declare(strict_types=1);

namespace Componenta\Filesystem\Local;

use Componenta\Filesystem\{DirectoryInterface, DirectoryTreePlan, FileInterface, StoragePath};
use Componenta\Filesystem\Exception\{EntryAlreadyExistsException, FilesystemExceptionInterface, InvalidOperationException, InvalidPathException, ReadException, SizeLimitExceededException, TransferStreamCleanupException, TraversalLimitExceededException, WriteException};
use Componenta\Filesystem\Local\Exception\{MutationCleanupException, PartialDirectoryDeletionException, UnsafeEntryException};
use Componenta\Stdlib\{ResourceStreamWriter, StreamReader, StreamReadMode};
use Componenta\Stdlib\Exception\{ResourceStreamWriteExceptionInterface, StreamExceptionInterface, StreamSizeLimitException};

use function dirname;
use function min;
use function str_starts_with;
use function substr;

/** @internal Runs under LocalMutation's exclusive root or subtree protection. */
final readonly class LocalTreeMutation
{
    public function __construct(
        private LocalNamespace $namespace,
        private FilePublicationMode $publicationMode,
        private ?int $maxTreeEntries = null,
        private TreeDeletionSyncMode $treeDeletionSyncMode = TreeDeletionSyncMode::PerEntry,
        private ?int $maxTreeBytes = null,
    ) {}

    /** @return array{string, list<array{StoragePath, bool}>} Source native root and parent-before-child plan. */
    private function plan(StoragePath $source): array
    {
        [$root, $stat] = $this->namespace->requireEntry($source, true);
        $prefixLength = strlen($source->value);
        $plan = [[$source, true]];
        $seen = [$stat['ino'] => true];
        for ($i = 0; $i < count($plan); ++$i) {
            [$path, $directory] = $plan[$i];
            if (!$directory) continue;
            foreach ($this->namespace->names($root . substr($path->value, $prefixLength)) as $name) {
                if ($this->maxTreeEntries !== null && count($plan) >= $this->maxTreeEntries) {
                    throw new TraversalLimitExceededException('Directory mutation entry budget exceeded.');
                }
                // Unlike ordinary listing, never hide staging remnants in a tree mutation.
                if (str_starts_with($name, LocalNamespace::STAGING_PREFIX)) {
                    throw new UnsafeEntryException('Tree contains reserved staging entries.');
                }
                $child = $path->join($name);
                $entry = $this->namespace->lookup($child);
                if ($entry === null) throw new ReadException('Tree entry disappeared during preflight.');
                [, $childStat] = $entry;
                $isDirectory = ($childStat['mode'] & 0170000) === 0040000;
                if ($isDirectory) {
                    if (isset($seen[$childStat['ino']])) throw new UnsafeEntryException('Tree contains an aliased directory.');
                    $seen[$childStat['ino']] = true;
                }
                $plan[] = [$child, $isDirectory];
            }
        }
        return [$root, $plan];
    }

    /** @return array{string, string, list<array{StoragePath, bool}>} */
    private function transferPlan(StoragePath $source, StoragePath $destination): array
    {
        if ($source->isRoot || $destination->isRoot || $source->equals($destination) || $source->isAncestorOf($destination)) {
            throw new InvalidOperationException('Invalid directory transfer destination.');
        }
        $this->namespace->requireEntry($source, true);
        [$target, $existing] = $this->namespace->target($destination);
        if ($existing !== null) throw new EntryAlreadyExistsException('Destination already exists.');
        [$root, $plan] = $this->plan($source);
        foreach ($plan as [$path]) {
            $suffix = substr($path->value, strlen($source->value));
            $this->namespace->nativePath(new StoragePath($destination->value . $suffix));
        }
        return [$target, $root, $plan];
    }

    public function copy(StoragePath $source, StoragePath $destination): void
    {
        [$target, , $plan] = $this->transferPlan($source, $destination);
        $remaining = $this->maxTreeBytes;
        $this->publishTree($target, $plan, strlen($source->value),
            function (StoragePath $path, string $native, mixed $output, bool|FileInterface $entry) use (&$remaining): void {
                $this->copyFile($path, $native, $output, $remaining);
            });
    }

    public function import(DirectoryInterface $source, StoragePath $destination, ?int $maxEntries, ?int $maxBytes): void
    {
        DirectoryTreePlan::validateLimits($maxEntries, $maxBytes);
        [$target, $existing] = $this->namespace->target($destination);
        if ($existing !== null) throw new EntryAlreadyExistsException('Destination already exists.');
        if ($this->maxTreeEntries !== null) $maxEntries = min($maxEntries ?? $this->maxTreeEntries, $this->maxTreeEntries);
        if ($this->maxTreeBytes !== null) $maxBytes = min($maxBytes ?? $this->maxTreeBytes, $this->maxTreeBytes);
        $plan = DirectoryTreePlan::build($source, $destination, $maxEntries);
        foreach ($plan as [$path]) $this->namespace->nativePath($path);
        $remaining = $maxBytes;
        $this->publishTree($target, $plan, strlen($destination->value),
            function (StoragePath $path, string $native, mixed $output, bool|FileInterface $entry) use (&$remaining): void {
                if (!$entry instanceof FileInterface) throw new \LogicException('Expected import file.');
                $this->copyImportedFile($entry, $native, $output, $remaining);
            });
    }

    /**
     * @param list<array{StoragePath, bool|FileInterface}> $plan
     * @param callable(StoragePath, string, resource, bool|FileInterface): void $copyFile
     */
    private function publishTree(string $target, array $plan, int $prefixLength, callable $copyFile): void
    {
        $container = LocalStaging::pathFor($target);
        $stage = $container . '/' . LocalStaging::PAYLOAD;
        // Preflight the actual staging paths as well as the final logical paths.
        $stageLength = strlen($stage);
        foreach ($plan as [$path]) {
            if ($stageLength + strlen($path->value) - $prefixLength > 4095) {
                throw new InvalidPathException('Staging path exceeds Linux pathname limit.');
            }
        }
        LocalStaging::create($container);
        // Created entries are always a prefix of the validated plan.
        $created = 0;
        $published = false;
        $failure = null;
        try {
            foreach ($plan as [$path, $entry]) {
                $native = $stage . substr($path->value, $prefixLength);
                if ($entry === true) {
                    if (!@mkdir($native, 0700)) throw new WriteException('Cannot create staged directory.');
                    ++$created;
                    if (!@chmod($native, 0700)) throw new WriteException('Cannot set staged directory permissions.');
                } else {
                    $output = @fopen($native, 'x+b');
                    if ($output === false) throw new WriteException('Cannot create staged file.');
                    ++$created;
                    $copyFile($path, $native, $output, $entry);
                }
            }
            if ($this->publicationMode === FilePublicationMode::Synced) {
                for ($i = $created - 1; $i >= 0; --$i) {
                    if ($plan[$i][1] === true) LocalSync::directory($stage . substr($plan[$i][0]->value, $prefixLength), false);
                }
            }
            if (!@rename($stage, $target)) throw new WriteException('Cannot publish staged directory tree.');
            $published = true;
            if ($this->publicationMode === FilePublicationMode::Synced) LocalSync::directory($container, true);
        } catch (\Throwable $e) {
            $failure = $e;
            throw $e;
        } finally {
            if (!$published) self::cleanup($plan, $created, $stage, $prefixLength, $failure);
            LocalStaging::finish($container, $published, $failure);
        }
        if ($this->publicationMode === FilePublicationMode::Synced) LocalSync::directory(dirname($target), true);
    }

    /** @param resource $output */
    private function copyFile(StoragePath $source, string $target, $output, ?int &$remaining): void
    {
        $failure = null;
        try {
            if (!@chmod($target, 0600)) throw new WriteException('Cannot set staged file permissions.');
            $input = $this->namespace->open($source);
            $readFailure = null;
            try {
                $stat = fstat($input);
                if ($stat === false) throw new ReadException('Cannot inspect source file.');
                if ($remaining !== null && $stat['size'] > $remaining) {
                    throw new SizeLimitExceededException('Directory copy byte budget exceeded.');
                }
                // A configured budget also bounds actual native data transfer;
                // do not rely solely on the preceding stat observation.
                $copied = $remaining === null
                    ? @stream_copy_to_stream($input, $output)
                    : @stream_copy_to_stream($input, $output, $remaining);
                // Native optimized copying can reach the expected size without setting EOF.
                if ($copied === false || $copied !== $stat['size'] || @fread($input, 1) !== '' || !feof($input)) {
                    throw new WriteException('Cannot copy the complete source file.');
                }
                if ($remaining !== null) $remaining -= $copied;
                if (!@fflush($output)) throw new WriteException('Cannot flush copied file.');
                if ($this->publicationMode === FilePublicationMode::Synced) LocalSync::resource($output, false);
            } catch (\Throwable $e) {
                $readFailure = $e;
                throw $e;
            } finally {
                LocalSync::close($input, false, $readFailure);
            }
        } catch (\Throwable $e) {
            $failure = $e;
            throw $e;
        } finally {
            LocalSync::close($output, false, $failure);
        }
    }

    /** @param resource $output */
    private function copyImportedFile(FileInterface $source, string $target, $output, ?int &$remaining): void
    {
        $failure = null;
        try {
            if (!@chmod($target, 0600)) throw new WriteException('Cannot set staged file permissions.');
            $input = $source->readStream();
            $readFailure = null;
            try {
                ResourceStreamWriter::writeChunks($output, StreamReader::readChunks($input, maxBytes: $remaining, mode: StreamReadMode::Consume));
                if (!@fflush($output)) throw new WriteException('Cannot flush imported file.');
                if ($remaining !== null) {
                    $stat = fstat($output);
                    if ($stat === false) throw new WriteException('Cannot inspect staged file size.');
                    if ($stat['size'] > $remaining) throw new SizeLimitExceededException('Directory import byte budget exceeded.');
                    $remaining -= $stat['size'];
                }
                if ($this->publicationMode === FilePublicationMode::Synced) LocalSync::resource($output, false);
            } catch (\Throwable $e) {
                $readFailure = match (true) {
                    $e instanceof StreamSizeLimitException => new SizeLimitExceededException('Directory import byte budget exceeded.', previous: $e),
                    $e instanceof StreamExceptionInterface => new ReadException('Cannot read imported file.', previous: $e),
                    $e instanceof ResourceStreamWriteExceptionInterface => new WriteException('Cannot write imported file.', previous: $e),
                    $e instanceof FilesystemExceptionInterface => $e,
                    $e instanceof \RuntimeException => new ReadException('Cannot consume imported file stream.', previous: $e),
                    default => $e,
                };
                throw $readFailure;
            } finally {
                try { $input->close(); }
                catch (\Throwable $cleanup) { throw new TransferStreamCleanupException(false, $readFailure, $cleanup); }
            }
        } catch (\Throwable $e) {
            $failure = $e;
            throw $e;
        } finally {
            LocalSync::close($output, false, $failure);
        }
    }

    /** @param list<array{StoragePath, bool|FileInterface}> $plan */
    private static function cleanup(array $plan, int $created, string $stage, int $prefixLength, ?\Throwable $failure): void
    {
        $cleanup = null;
        for ($i = $created - 1; $i >= 0; --$i) {
            [$path, $entry] = $plan[$i];
            $native = $stage . substr($path->value, $prefixLength);
            try {
                if (!($entry === true ? @rmdir($native) : @unlink($native))) throw new WriteException('Cannot remove staged tree entry.');
            } catch (\Throwable $e) {
                $cleanup ??= $e;
            }
        }
        if ($cleanup !== null) throw new MutationCleanupException(false, $failure, $cleanup);
    }

    public function move(StoragePath $source, StoragePath $destination): void
    {
        [$target, $root] = $this->transferPlan($source, $destination);
        $parents = $this->publicationMode === FilePublicationMode::Synced
            ? LocalSync::moveParents($source, $destination) : null;
        if (!@rename($root, $target)) throw new WriteException('Cannot move local directory.');
        if ($parents !== null) {
            LocalSync::afterMove($this->namespace, $destination, $parents, true);
        }
    }

    public function delete(StoragePath $source): void
    {
        if ($source->isRoot) throw new InvalidOperationException('Cannot delete storage root.');
        if ($this->namespace->lookup($source) === null) return;
        [$root, $plan] = $this->plan($source);
        $prefixLength = strlen($source->value);
        $synced = $this->publicationMode === FilePublicationMode::Synced;
        $syncParents = [];
        if ($synced) {
            // Validate every synchronization address before the first removal.
            // Reverse breadth-first sibling groups share one parent object.
            // Retain a parent only at the start of each group, not per file.
            $parent = null;
            for ($i = count($plan) - 1; $i >= 0; --$i) {
                $path = $plan[$i][0];
                if ($parent === null || !$path->isDirectChildOf($parent)) {
                    $parent = $path->parent ?? throw new \LogicException('Cannot delete the storage root.');
                    $syncParents[$i] = $parent;
                }
            }
        }
        $removed = 0;
        $parent = null;
        $pendingParent = null;
        // Reverse breadth-first plan: siblings are contiguous and every child
        // is removed before its parent. Only one parent can be dirty at a time.
        for ($i = count($plan) - 1; $i >= 0; --$i) {
            [$path, $directory] = $plan[$i];
            $native = $root . substr($path->value, $prefixLength);
            $parent = $syncParents[$i] ?? $parent;
            if ($pendingParent !== null && $parent !== null && !$pendingParent->equals($parent)) {
                LocalSync::namespaceDirectory($this->namespace, $pendingParent, $removed, false);
                $pendingParent = null;
            }
            try {
                if (!($directory ? @rmdir($native) : @unlink($native))) throw new WriteException('Cannot remove tree entry.');
                ++$removed;
            } catch (\Throwable $failure) {
                $error = $removed === 0 ? $failure : new PartialDirectoryDeletionException($removed, $path, $failure);
                if ($pendingParent !== null) {
                    LocalSync::namespaceDirectory($this->namespace, $pendingParent, $removed, false, $error);
                }
                throw $error;
            }
            if ($parent !== null) {
                if ($this->treeDeletionSyncMode === TreeDeletionSyncMode::PerEntry) {
                    LocalSync::namespaceDirectory($this->namespace, $parent, $removed, $i === 0);
                } else {
                    $pendingParent = $parent;
                }
            }
        }
        if ($pendingParent !== null) {
            LocalSync::namespaceDirectory($this->namespace, $pendingParent, $removed, true);
        }
    }
}
