<?php

declare(strict_types=1);

namespace Componenta\Filesystem\Local;

use Componenta\Filesystem\Exception\WriteException;
use Componenta\Filesystem\StoragePath;
use Componenta\Filesystem\Local\Exception\{MutationCleanupException, NamespaceSyncException, PublicationSyncException};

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

    /** Synchronize a still-existing directory after a confirmed namespace mutation. */
    public static function namespaceDirectory(
        LocalNamespace $namespace,
        StoragePath $directory,
        int $changedEntries,
        bool $completed,
        ?\Throwable $operationFailure = null,
    ): void {
        try {
            [$native] = $namespace->requireEntry($directory, true);
            self::directory($native, true);
        } catch (\Throwable $failure) {
            throw new NamespaceSyncException($directory, $changedEntries, $completed, $failure, $operationFailure);
        }
    }

    /** Resolve both logical parents before rename, while failure is still noncommitting.
     * @return array{StoragePath, StoragePath}
     */
    public static function moveParents(StoragePath $source, StoragePath $destination): array
    {
        return [
            $source->parent ?? throw new \LogicException('Cannot move the storage root.'),
            $destination->parent ?? throw new \LogicException('Cannot replace the storage root.'),
        ];
    }

    /** Synchronize the renamed directory (if any), destination parent, then source parent.
     * @param array{StoragePath, StoragePath} $parents Previously admitted source/destination parents.
     */
    public static function afterMove(
        LocalNamespace $namespace,
        StoragePath $destination,
        array $parents,
        bool $directory,
    ): void {
        [$sourceParent, $destinationParent] = $parents;
        if ($directory) self::namespaceDirectory($namespace, $destination, 1, true);
        self::namespaceDirectory($namespace, $destinationParent, 1, true);
        if ($sourceParent->value !== $destinationParent->value) {
            self::namespaceDirectory($namespace, $sourceParent, 1, true);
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
