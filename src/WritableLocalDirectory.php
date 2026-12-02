<?php

declare(strict_types=1);

namespace Componenta\Filesystem\Local;

use Componenta\Filesystem\{CopyableDirectoryInterface, DirectoryInterface, ExclusiveCreatableDirectoryInterface, MovableDirectoryInterface, RecursiveDeletableDirectoryInterface, StoragePath, TimestampWritableEntryInterface, TreeImportableDirectoryInterface, WritableDirectoryInterface};

final class WritableLocalDirectory extends LocalDirectory implements TreeImportableDirectoryInterface, WritableDirectoryInterface, ExclusiveCreatableDirectoryInterface, RecursiveDeletableDirectoryInterface, CopyableDirectoryInterface, MovableDirectoryInterface, TimestampWritableEntryInterface
{
    public ?self $parent { get => $this->path->parent === null ? null : $this->writable->directory($this->path->parent); }

    /** @internal Obtain handles from WritableLocalFilesystem. */
    public function __construct(private readonly WritableLocalFilesystem $writable, LocalNamespace $namespace, StoragePath $path, private readonly LocalMutation $mutation)
    {
        parent::__construct($writable, $namespace, $path);
    }
    public function file(string $name): WritableLocalFile { return $this->writable->file($this->path->join($name)); }
    public function directory(string $name): self { return $this->writable->directory($this->path->join($name)); }
    public function setTimestamps(\DateTimeImmutable $modifiedAt, \DateTimeImmutable $accessedAt): void
    {
        $this->mutation->setTimestamps($this->path, true, $modifiedAt, $accessedAt);
    }
    public function importFrom(DirectoryInterface $source, ?int $maxEntries = null, ?int $maxBytes = null): void
    {
        if ($source instanceof LocalDirectory && $this->overlapsStorage($source)) {
            throw new \Componenta\Filesystem\Exception\InvalidOperationException('Portable directory import requires disjoint local storage roots.');
        }
        $this->mutation->importDirectory($source, $this->path, $maxEntries, $maxBytes);
    }
    /**
     * Create new direct files under one admission; not an atomic batch.
     * Each item is [one basename segment, binary content].
     * @param iterable<array{string,string}> $files
     */
    public function createFiles(iterable $files, int $maxEntries = 10000, ?int $maxBytes = null): void
    {
        $this->mutation->createFiles($this->path, $files, $maxEntries, $maxBytes);
    }

    public function create(bool $recursive = false): void { $this->mutation->createDirectory($this->path, $recursive); }
    public function createExclusive(): void { $this->mutation->createDirectoryExclusive($this->path); }
    public function delete(): void { $this->mutation->delete($this->path, true); }
    public function deleteRecursively(): void { $this->mutation->deleteRecursively($this->path); }
    public function copyTo(StoragePath $destination): self
    {
        $this->mutation->copyDirectory($this->path, $destination);
        return $this->writable->directory($destination);
    }
    public function moveTo(StoragePath $destination): self
    {
        $this->mutation->moveDirectory($this->path, $destination);
        return $this->writable->directory($destination);
    }
}
