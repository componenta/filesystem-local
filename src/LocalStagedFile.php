<?php

declare(strict_types=1);

namespace Componenta\Filesystem\Local;

use Componenta\Filesystem\Exception\{FilesystemExceptionInterface, SizeLimitExceededException, WriteException};
use Componenta\Filesystem\Local\Exception\MutationCleanupException;
use Componenta\Stdlib\ResourceStreamWriter;
use Componenta\Stdlib\Exception\{ResourceStreamWriteExceptionInterface, StreamExceptionInterface, StreamSizeLimitException};

use function dirname;

/** @internal One private staging attempt. The caller owns topology protection. */
final class LocalStagedFile
{
    private readonly string $directory;
    private readonly string $temporary;
    private readonly string $stagingParent;
    /** @var resource|null */
    private mixed $handle = null;
    private bool $created = false;
    private bool $prepared = false;
    private bool $published = false;
    /** Whether native publication has been confirmed by a successful rename. */
    public bool $isPublished { get => $this->published; }
    private bool $finished = false;

    public function __construct(private readonly string $target, private readonly FilePublicationMode $publicationMode, ?string $stagingParent = null)
    {
        $this->stagingParent = $stagingParent ?? dirname($target);
        $this->directory = LocalStaging::pathFor($this->stagingParent . '/data');
        $this->temporary = $this->directory . '/' . LocalStaging::PAYLOAD;
        LocalStaging::create($this->directory);
    }

    /** Complete a non-deferred attempt while preserving the original failure.
     * @param iterable<string> $chunks
     */
    public function write(iterable $chunks): void
    {
        $failure = null;
        try {
            $this->prepare($chunks);
            $this->publish();
        } catch (\Throwable $e) {
            $failure = $e;
            throw $e;
        } finally {
            $this->finish($failure);
        }
    }

    /** @param iterable<string> $chunks */
    public function prepare(iterable $chunks): void
    {
        if ($this->created || $this->finished) throw new \LogicException('Staging attempt is not fresh.');
        $handle = @fopen($this->temporary, 'x+b');
        if ($handle === false) throw new WriteException('Cannot create staging file.');
        $this->handle = $handle;
        $this->created = true;
        if (!@chmod($this->temporary, 0600)) throw new WriteException('Cannot set private staging file permissions.');
        try {
            ResourceStreamWriter::writeChunks($handle, $chunks);
        } catch (\Throwable $e) {
            // The input iterable is lazy and can throw independently of the
            // writer's declared exceptions, including during EOF inspection.
            throw match (true) {
                $e instanceof StreamSizeLimitException => new SizeLimitExceededException('Input stream exceeds byte limit.', previous: $e),
                $e instanceof StreamExceptionInterface => new WriteException('Cannot consume input stream.', previous: $e),
                $e instanceof ResourceStreamWriteExceptionInterface => new WriteException('Cannot write staged content.', previous: $e),
                $e instanceof FilesystemExceptionInterface => $e,
                $e instanceof \RuntimeException => new WriteException('Cannot consume input stream.', previous: $e),
                default => $e,
            };
        }
        if (!@fflush($handle)) throw new WriteException('Cannot flush staged content.');
        if ($this->publicationMode === FilePublicationMode::Synced) LocalSync::resource($handle, false);
        if (!@fclose($handle)) throw new WriteException('Cannot close staged content.');
        $this->handle = null;
        $this->prepared = true;
    }

    /** Caller holds destination locks through publication, cleanup and synchronization. */
    public function publish(): void
    {
        if (!$this->prepared || $this->finished) throw new \LogicException('Staging attempt cannot be published.');
        $failure = null;
        try {
            if (!@rename($this->temporary, $this->target)) throw new WriteException('Cannot publish staged content.');
            $this->published = true;
            if ($this->publicationMode === FilePublicationMode::Synced) LocalSync::directory($this->directory, true);
        } catch (\Throwable $e) {
            $failure = $e;
            throw $e;
        } finally {
            $this->finish($failure);
        }
        if ($this->publicationMode === FilePublicationMode::Synced) {
            $parent = dirname($this->target);
            LocalSync::directory($parent, true);
            if ($parent !== $this->stagingParent) LocalSync::directory($this->stagingParent, true);
        }
    }

    /** Attempt cleanup exactly once; an unsuccessful attempt remains recoverable where verified. */
    public function finish(?\Throwable $failure): void
    {
        if ($this->finished) return;
        $this->finished = true;
        $cleanup = null;
        foreach ([
            fn(): bool => !is_resource($this->handle) || @fclose($this->handle),
            fn(): bool => !$this->created || $this->published || @unlink($this->temporary),
        ] as $remove) {
            try {
                if (!$remove()) throw new WriteException('Cannot clean staged file.');
            } catch (\Throwable $error) { $cleanup ??= $error; }
        }
        $this->handle = null;
        if ($cleanup !== null) throw new MutationCleanupException($this->published, $failure, $cleanup);
        LocalStaging::finish($this->directory, $this->published, $failure);
    }
}
