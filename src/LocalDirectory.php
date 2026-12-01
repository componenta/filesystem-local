<?php

declare(strict_types=1);

namespace Componenta\Filesystem\Local;

use Componenta\Filesystem\{DirectoryInterface, DirectoryIterator, StoragePath};

final class LocalDirectory implements DirectoryInterface
{
    public string $name { get => $this->path->basename; }
    public ?self $parent { get => $this->path->parent === null ? null : $this->filesystem->directory($this->path->parent); }

    /** @internal Obtain handles from LocalFilesystem. */
    public function __construct(private readonly LocalFilesystem $filesystem, private readonly LocalNamespace $namespace, public readonly StoragePath $path) {}
    public function exists(): bool { return $this->namespace->exists($this->path, true); }
    public function file(string $name): LocalFile { return $this->filesystem->file($this->path->join($name)); }
    public function directory(string $name): self { return $this->filesystem->directory($this->path->join($name)); }
    public function getIterator(): DirectoryIterator { return $this->filesystem->iteratorFor($this->path); }
}
