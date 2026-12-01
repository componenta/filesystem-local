<?php

declare(strict_types=1);

namespace Componenta\Filesystem\Local;

use Componenta\Filesystem\{StoragePath, WritableFilesystemInterface};
use Psr\Http\Message\StreamFactoryInterface;

final class WritableLocalFilesystem extends LocalFilesystem implements WritableFilesystemInterface
{
    public WritableLocalDirectory $root { get => $this->directory(); }
    private readonly LocalMutation $mutation;

    public function __construct(string $root, StreamFactoryInterface $streams)
    {
        parent::__construct($root, $streams);
        $this->mutation = new LocalMutation($this->namespace);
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
