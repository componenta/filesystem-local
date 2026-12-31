<?php

declare(strict_types=1);

namespace Componenta\Filesystem\Local;

use Componenta\Filesystem\{DirectoryInterface, DirectoryIterator, DirectoryMetadata, DirectoryMetadataProviderInterface, StoragePath};

use function str_starts_with;

class LocalDirectory implements DirectoryMetadataProviderInterface
{
    public string $name { get => $this->path->basename; }
    public ?self $parent { get => $this->path->parent === null ? null : $this->filesystem->directory($this->path->parent); }

    /** @internal Obtain handles from LocalFilesystem. */
    public function __construct(private readonly LocalFilesystem $filesystem, private readonly LocalNamespace $namespace, public readonly StoragePath $path) {}
    /** @internal Reject overlapping native roots for portable directory transfers. */
    final protected function overlapsStorage(self $other): bool
    {
        $root = $this->namespace->nativePath(new StoragePath());
        $otherRoot = $other->namespace->nativePath(new StoragePath());
        return $root === $otherRoot || str_starts_with($root, $otherRoot . '/') || str_starts_with($otherRoot, $root . '/');
    }

    public function metadata(): DirectoryMetadata { return $this->namespace->directoryMetadata($this->path); }
    public function exists(): bool { return $this->namespace->exists($this->path, true); }
    public function file(string $name): LocalFile { return $this->filesystem->file($this->path->join($name)); }
    public function directory(string $name): self { return $this->filesystem->directory($this->path->join($name)); }
    /** @return DirectoryIterator<\Componenta\Filesystem\FilesystemEntryInterface> */
    public function getIterator(): DirectoryIterator { return $this->filesystem->iteratorFor($this->path); }
}
