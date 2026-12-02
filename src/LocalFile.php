<?php

declare(strict_types=1);

namespace Componenta\Filesystem\Local;

use Componenta\Filesystem\{FileIterator, FileMetadata, FileMetadataProviderInterface, FileReadSourceInterface, RangeReadableFileInterface, StoragePath};
use Componenta\Filesystem\Exception\{FilesystemExceptionInterface, InvalidOperationException, ReadException, SizeLimitExceededException};
use Componenta\Filesystem\Local\Exception\ReadCleanupException;
use Componenta\Stdlib\{StreamReader, StreamReadMode};
use Componenta\Stdlib\Exception\{StreamLineSizeLimitException, StreamSizeLimitException};
use Psr\Http\Message\{StreamFactoryInterface, StreamInterface};

class LocalFile implements RangeReadableFileInterface, FileMetadataProviderInterface, FileReadSourceInterface
{
    public string $name { get => $this->path->basename; }
    public ?string $extension { get => $this->path->extension; }
    public LocalDirectory $parent { get => $this->filesystem->directory($this->path->parent ?? throw new \LogicException('Unexpected root file.')); }

    /** @internal Obtain handles from LocalFilesystem. */
    public function __construct(private readonly LocalFilesystem $filesystem, private readonly LocalNamespace $namespace, public readonly StoragePath $path, private readonly StreamFactoryInterface $streams)
    {
        if ($path->isRoot) throw new InvalidOperationException('The storage root is a directory.');
    }

    public function exists(): bool { return $this->namespace->exists($this->path, false); }
    public function getIterator(): FileIterator { return new FileIterator($this); }
    public function metadata(): FileMetadata { return $this->namespace->fileMetadata($this->path); }

    public function readStream(): StreamInterface
    {
        $resource = $this->namespace->open($this->path);
        $stream = null;
        try {
            $stream = $this->streams->createStreamFromResource($resource);
            if (!$stream->isReadable() || !$stream->isSeekable() || $stream->isWritable() || $stream->tell() !== 0) {
                throw new ReadException('Expected a seekable read-only stream at byte zero.');
            }
            return $stream;
        } catch (\Throwable $failure) {
            $wrapperFailure = null;
            $nativeFailure = null;
            try {
                if ($stream !== null) $stream->close();
            } catch (\Throwable $cleanup) {
                $wrapperFailure = $cleanup;
            }
            // A factory or wrapper may fail before releasing the raw handle.
            // Try its native fallback once, even if the wrapper close threw.
            if (is_resource($resource)) {
                try {
                    LocalNamespace::closeReadHandle($resource);
                } catch (\Throwable $cleanup) {
                    $nativeFailure = $cleanup;
                }
            }
            if ($wrapperFailure !== null) {
                throw new ReadCleanupException($wrapperFailure, $failure, $nativeFailure);
            }
            if ($nativeFailure !== null) {
                throw new ReadCleanupException($nativeFailure, $failure);
            }
            throw self::translate($failure);
        }
    }

    private static function translate(\Throwable $failure): \Throwable
    {
        return match (true) {
            $failure instanceof FilesystemExceptionInterface => $failure,
            $failure instanceof StreamLineSizeLimitException, $failure instanceof StreamSizeLimitException => new SizeLimitExceededException('Local read exceeded a byte limit.', previous: $failure),
            $failure instanceof \RuntimeException => new ReadException('Local read failed.', previous: $failure),
            default => $failure,
        };
    }

    private static function close(StreamInterface $stream, ?\Throwable $failure): void
    {
        try { $stream->close(); }
        catch (\Throwable $cleanup) { throw new ReadCleanupException($cleanup, $failure); }
    }

    /** @param callable(StreamInterface): string $read */
    private function consume(callable $read): string
    {
        $stream = $this->readStream();
        $failure = null;
        try { return $read($stream); }
        catch (\Throwable $e) { $failure = self::translate($e); throw $failure; }
        finally { self::close($stream, $failure); }
    }

    /** @param callable(StreamInterface): iterable<int,string> $read
     * @return \Generator<int,string>
     */
    private function iterate(callable $read): \Generator
    {
        $stream = $this->readStream();
        $failure = null;
        try { foreach ($read($stream) as $bytes) yield $bytes; }
        catch (\Throwable $e) { $failure = self::translate($e); throw $failure; }
        finally { self::close($stream, $failure); }
    }

    private static function validateLimit(?int $limit): void
    {
        if ($limit !== null && $limit < 0) throw new \InvalidArgumentException('Limit must be nonnegative.');
    }

    public function read(?int $maxBytes = null): string
    {
        self::validateLimit($maxBytes);
        return $this->consume(static fn(StreamInterface $s): string => StreamReader::read($s, $maxBytes, StreamReadMode::Consume));
    }

    public function readRange(int $offset, int $length): string
    {
        if ($offset < 0 || $length < 0) throw new \InvalidArgumentException('Range must be nonnegative.');
        return $this->consume(static fn(StreamInterface $s): string => StreamReader::readRange($s, $offset, $length, StreamReadMode::Consume));
    }

    public function readLines(int $maxLineBytes, ?int $maxBytes): iterable
    {
        if ($maxLineBytes < 1) throw new \InvalidArgumentException('Line limit must be positive.');
        self::validateLimit($maxBytes);
        return $this->iterate(static function (StreamInterface $s) use ($maxBytes, $maxLineBytes): \Generator {
            yield from StreamReader::readLines($s, $maxBytes, $maxLineBytes, StreamReadMode::Consume);
        });
    }

    public function readChunks(int $chunkSize, ?int $maxBytes): iterable
    {
        if ($chunkSize < 1) throw new \InvalidArgumentException('Chunk size must be positive.');
        self::validateLimit($maxBytes);
        return $this->iterate(static function (StreamInterface $s) use ($chunkSize, $maxBytes): \Generator {
            yield from StreamReader::readChunks($s, $chunkSize, $maxBytes, StreamReadMode::Consume);
        });
    }
}
