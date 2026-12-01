<?php

declare(strict_types=1);

namespace Componenta\Filesystem\Local;

use Componenta\Filesystem\Exception\WriteException;
use Componenta\Filesystem\Local\Exception\{MutationCleanupException, PublicationSyncException};

/** @internal Synchronization does not imply publication, and vice versa. */
final class LocalSync
{
    /** @param resource $handle */
    public static function resource($handle, bool $published): void
    {
        try {
            $synced = @fsync($handle);
        } catch (\Throwable $failure) {
            throw new PublicationSyncException($published, $failure);
        }
        if (!$synced) throw new PublicationSyncException($published);
    }

    public static function directory(string $path, bool $published): void
    {
        try {
            $handle = @fopen($path, 'rb');
        } catch (\Throwable $failure) {
            throw new PublicationSyncException($published, $failure);
        }
        if ($handle === false) throw new PublicationSyncException($published);
        $failure = null;
        try {
            self::resource($handle, $published);
        } catch (\Throwable $e) {
            $failure = $e;
            throw $e;
        } finally {
            self::close($handle, $published, $failure);
        }
    }

    /** @param resource $handle */
    public static function close($handle, ?bool $published, ?\Throwable $failure): void
    {
        try {
            if (!@fclose($handle)) throw new WriteException('Cannot close native mutation resource.');
        } catch (\Throwable $cleanup) {
            throw new MutationCleanupException($published, $failure, $cleanup);
        }
    }
}
