<?php

declare(strict_types=1);

namespace Componenta\Filesystem\Local;

use Componenta\Filesystem\{DirectoryEntrySourceInterface, DirectoryIterator, FilesystemEntryInterface, FilesystemInterface, StoragePath};
use Componenta\Filesystem\Exception\InvalidOperationException;
use Psr\Http\Message\StreamFactoryInterface;

/** Read-only adapter for an application-controlled local directory. */
class LocalFilesystem implements FilesystemInterface, DirectoryEntrySourceInterface
{
    public LocalDirectory $root { get => $this->directory(); }
    protected readonly LocalNamespace $namespace;

    public function __construct(
        string $root,
        protected readonly StreamFactoryInterface $streams,
        public readonly int $maxBufferedDirectoryNames = 65536,
    ) {
        $this->namespace = new LocalNamespace($root, $maxBufferedDirectoryNames);
    }

    private function __clone() {}

    /** @return never */
    public function __serialize(): array
    {
        throw new InvalidOperationException('Local storage cannot be serialized.');
    }

    /** @param array<mixed> $data */
    public function __unserialize(array $data): void
    {
        throw new InvalidOperationException('Local storage cannot be unserialized.');
    }

    public function file(StoragePath|string $path): LocalFile
    {
        return new LocalFile($this, $this->namespace, is_string($path) ? new StoragePath($path) : $path, $this->streams);
    }

    public function directory(StoragePath|string $path = ''): LocalDirectory
    {
        return new LocalDirectory($this, $this->namespace, is_string($path) ? new StoragePath($path) : $path);
    }

    /** @return iterable<FilesystemEntryInterface> */
    public function entries(StoragePath $path): iterable
    {
        foreach ($this->namespace->children($path) as [$child, $directory]) {
            yield $directory ? $this->directory($child) : $this->file($child);
        }
    }

    /** @return DirectoryIterator<FilesystemEntryInterface> */
    public function iteratorFor(StoragePath $path): DirectoryIterator { return new DirectoryIterator($this, $path); }
}
