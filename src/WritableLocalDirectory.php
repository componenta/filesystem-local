<?php

declare(strict_types=1);

namespace Componenta\Filesystem\Local;

use Componenta\Filesystem\{CopyableDirectoryInterface, CreatableDirectoryInterface, MovableDirectoryInterface, RecursiveDeletableDirectoryInterface, StoragePath, WritableDirectoryInterface};

final class WritableLocalDirectory extends LocalDirectory implements WritableDirectoryInterface, CreatableDirectoryInterface, RecursiveDeletableDirectoryInterface, CopyableDirectoryInterface, MovableDirectoryInterface
{
    public ?self $parent { get => $this->path->parent === null ? null : $this->writable->directory($this->path->parent); }

    /** @internal Obtain handles from WritableLocalFilesystem. */
    public function __construct(private readonly WritableLocalFilesystem $writable, LocalNamespace $namespace, StoragePath $path, private readonly LocalMutation $mutation)
    {
        parent::__construct($writable, $namespace, $path);
    }
    public function file(string $name): WritableLocalFile { return $this->writable->file($this->path->join($name)); }
    public function directory(string $name): self { return $this->writable->directory($this->path->join($name)); }
    public function create(bool $recursive = false): void { $this->mutation->createDirectory($this->path, $recursive); }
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
