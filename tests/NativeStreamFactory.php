<?php

declare(strict_types=1);

namespace Componenta\Filesystem\Local\Tests;

use Psr\Http\Message\{StreamFactoryInterface, StreamInterface};

/** Test-only native resource wrapper for offline I/O tests. */
final class NativeStreamFactory implements StreamFactoryInterface
{
    public function createStream(string $content = ''): StreamInterface
    {
        $resource = fopen('php://temp', 'w+b');
        if ($resource === false) throw new \RuntimeException('Cannot open test stream.');
        fwrite($resource, $content); rewind($resource);
        return new NativeStream($resource);
    }
    public function createStreamFromFile(string $filename, string $mode = 'r'): StreamInterface
    {
        $resource = fopen($filename, $mode);
        if ($resource === false) throw new \RuntimeException('Cannot open test stream.');
        return new NativeStream($resource);
    }
    public function createStreamFromResource($resource): StreamInterface { return new NativeStream($resource); }
}
final class NativeStream implements StreamInterface
{
    public static int $openCount = 0;
    /** @param resource|null $resource */
    public function __construct(private mixed $resource) { ++self::$openCount; }
    /** @return resource */
    private function handle() { return is_resource($this->resource) ? $this->resource : throw new \RuntimeException('Closed stream.'); }
    public function __destruct() { $this->close(); }
    public function __toString(): string { try { $this->rewind(); return $this->getContents(); } catch (\Throwable) { return ''; } }
    public function close(): void { $resource = $this->detach(); if (is_resource($resource)) fclose($resource); }
    public function detach() { $resource = $this->resource; if ($resource !== null) --self::$openCount; $this->resource = null; return $resource; }
    public function getSize(): ?int { if ($this->resource === null) return null; $stat = fstat($this->handle()); return $stat === false ? null : $stat['size']; }
    public function tell(): int { $position = ftell($this->handle()); return $position === false ? throw new \RuntimeException('Cannot tell.') : $position; }
    public function eof(): bool { return feof($this->handle()); }
    public function isSeekable(): bool { return is_resource($this->resource) && stream_get_meta_data($this->resource)['seekable']; }
    public function seek(int $offset, int $whence = SEEK_SET): void { if (fseek($this->handle(), $offset, $whence) !== 0) throw new \RuntimeException('Cannot seek.'); }
    public function rewind(): void { $this->seek(0); }
    public function isWritable(): bool { return is_resource($this->resource) && strpbrk(stream_get_meta_data($this->resource)['mode'], 'waxc+') !== false; }
    public function write(string $string): int { $written = fwrite($this->handle(), $string); return $written === false ? throw new \RuntimeException('Cannot write.') : $written; }
    public function isReadable(): bool { return is_resource($this->resource) && strpbrk(stream_get_meta_data($this->resource)['mode'], 'r+') !== false; }
    public function read(int $length): string { if ($length === 0) return ''; $data = fread($this->handle(), $length); return $data === false ? throw new \RuntimeException('Cannot read.') : $data; }
    public function getContents(): string { $data = stream_get_contents($this->handle()); return $data === false ? throw new \RuntimeException('Cannot read.') : $data; }
    public function getMetadata(?string $key = null) { $metadata = is_resource($this->resource) ? stream_get_meta_data($this->resource) : []; return $key === null ? $metadata : ($metadata[$key] ?? null); }
}
