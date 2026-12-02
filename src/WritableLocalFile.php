<?php

declare(strict_types=1);

namespace Componenta\Filesystem\Local;

use Componenta\Filesystem\{AppendableFileInterface, ConditionalStreamWritableFileInterface, ConditionalWritableFileInterface, CopyableFileInterface, DeletableFileInterface, MovableFileInterface, StoragePath, TimestampWritableEntryInterface, WriteMode};
use Componenta\Stdlib\{StreamReader, StreamReadMode};
use Psr\Http\Message\{StreamFactoryInterface, StreamInterface};

final class WritableLocalFile extends LocalFile implements ConditionalWritableFileInterface, ConditionalStreamWritableFileInterface, AppendableFileInterface, CopyableFileInterface, MovableFileInterface, DeletableFileInterface, TimestampWritableEntryInterface
{
    public WritableLocalDirectory $parent { get => $this->writable->directory($this->path->parent ?? throw new \LogicException('Unexpected root file.')); }

    /** @internal Obtain handles from WritableLocalFilesystem. */
    public function __construct(private readonly WritableLocalFilesystem $writable, LocalNamespace $namespace, StoragePath $path, StreamFactoryInterface $streams, private readonly LocalMutation $mutation)
    {
        parent::__construct($writable, $namespace, $path, $streams);
    }

    public function setTimestamps(\DateTimeImmutable $modifiedAt, \DateTimeImmutable $accessedAt): void
    {
        $this->mutation->setTimestamps($this->path, false, $modifiedAt, $accessedAt);
    }

    public function write(string $content): void { $this->writeWithMode($content, WriteMode::Upsert); }
    public function writeWithMode(string $content, WriteMode $mode): void { $this->mutation->write($this->path, [$content], $mode); }
    /** Prepared mode delays destination admission until the complete input has been staged. */
    public function writeStream(
        StreamInterface $stream,
        ?int $maxBytes = null,
        StreamWriteMode $streamMode = StreamWriteMode::Locked,
        WriteMode $writeMode = WriteMode::Upsert,
    ): void {
        $chunks = StreamReader::readChunks($stream, maxBytes: $maxBytes, mode: StreamReadMode::Consume);
        if ($streamMode === StreamWriteMode::Prepared) {
            $this->mutation->writePrepared($this->path, $chunks, $writeMode);
        } else {
            $this->mutation->write($this->path, $chunks, $writeMode);
        }
    }
    public function writeStreamWithMode(StreamInterface $stream, WriteMode $mode, ?int $maxBytes = null): void
    {
        $this->writeStream($stream, $maxBytes, writeMode: $mode);
    }
    /** In-place append is adapter-specific and can expose partial writes on failure. */
    public function append(string $content, AppendMode $mode = AppendMode::Atomic): void { $this->mutation->append($this, $content, $mode); }
    public function delete(): void { $this->mutation->delete($this->path, false); }
    public function copyTo(StoragePath $destination): self
    {
        $this->mutation->copy($this, $destination);
        return $this->writable->file($destination);
    }
    public function moveTo(StoragePath $destination): self
    {
        $this->mutation->moveFile($this->path, $destination);
        return $this->writable->file($destination);
    }
}
