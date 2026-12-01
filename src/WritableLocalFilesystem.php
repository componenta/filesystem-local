<?php

declare(strict_types=1);

namespace Componenta\Filesystem\Local;

use Componenta\Filesystem\{StoragePath, WritableFilesystemInterface};
use Psr\Http\Message\StreamFactoryInterface;

final class WritableLocalFilesystem extends LocalFilesystem implements WritableFilesystemInterface
{
    public WritableLocalDirectory $root { get => $this->directory(); }
    private readonly LocalMutation $mutation;

    public function __construct(
        string $root,
        StreamFactoryInterface $streams,
        public readonly FilePublicationMode $publicationMode = FilePublicationMode::Atomic,
        public readonly int $lockWaitMilliseconds = 0,
    ) {
        if ($lockWaitMilliseconds < 0 || $lockWaitMilliseconds > intdiv(PHP_INT_MAX, 1000000)) {
            throw new \InvalidArgumentException('Invalid lock wait budget.');
        }
        if ($publicationMode === FilePublicationMode::Synced && !function_exists('fsync')) {
            throw new \InvalidArgumentException('Native fsync is unavailable.');
        }
        parent::__construct($root, $streams);
        $this->mutation = new LocalMutation($this->namespace, $publicationMode, $lockWaitMilliseconds);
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
