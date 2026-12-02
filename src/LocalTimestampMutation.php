<?php

declare(strict_types=1);

namespace Componenta\Filesystem\Local;

use Componenta\Filesystem\Exception\WriteException;
use Componenta\Filesystem\Local\Exception\{TimestampUpdateException, UnsafeEntryException};
use Componenta\Filesystem\StoragePath;

/** @internal Called only under the entry's mutation protection. */
final class LocalTimestampMutation
{
    private function __construct() {}

    public static function apply(
        LocalNamespace $namespace,
        StoragePath $path,
        bool $directory,
        int $mtime,
        int $atime,
        FilePublicationMode $mode,
    ): void {
        // touch would create a missing file. Never invoke it without first
        // validating the existing kind and address under mutation protection.
        [$native, $before] = $namespace->requireEntry($path, $directory);
        $handle = null;
        $attempted = false;
        $confirmed = false;
        $failure = null;
        try {
            if ($mode === FilePublicationMode::Synced) {
                // Acquire a sync-capable descriptor before changing the entry.
                $handle = @fopen($native, 'rb');
                if ($handle === false) throw new WriteException('Cannot open entry for timestamp synchronization.');
                $actual = fstat($handle);
                [, $afterOpen] = $namespace->requireEntry($path, $directory);
                if ($actual === false || !self::sameIdentity($before, $actual)
                    || !self::sameIdentity($actual, $afterOpen)
                    || (!$directory && $actual['nlink'] !== 1)) {
                    throw new UnsafeEntryException('Native entry identity changed before timestamp update.');
                }
            }

            $attempted = true;
            if (!@touch($native, $mtime, $atime)) throw new WriteException('Cannot update native timestamps.');
            try {
                [, $after] = $namespace->requireEntry($path, $directory);
                if (!self::sameIdentity($before, $after)) {
                    throw new UnsafeEntryException('Native entry identity changed during timestamp update.');
                }
                // Filesystems can clamp an unsupported time even when touch
                // returns true. Confirm both requested seconds explicitly.
                if ($after['mtime'] !== $mtime || $after['atime'] !== $atime) {
                    throw new WriteException('Native timestamps do not match the requested seconds.');
                }
                $confirmed = true;
                if (is_resource($handle)) LocalSync::resource($handle, true);
            } catch (\Throwable $e) {
                throw new TimestampUpdateException($path, $confirmed, $e);
            }
        } catch (\Throwable $e) {
            $failure = $e;
            throw $e;
        } finally {
            if (is_resource($handle)) {
                LocalSync::close($handle, $confirmed ? true : ($attempted ? null : false), $failure);
            }
        }
    }

    /**
     * @param array<string|int, int> $a
     * @param array<string|int, int> $b
     */
    private static function sameIdentity(array $a, array $b): bool
    {
        return $a['dev'] === $b['dev'] && $a['ino'] === $b['ino']
            && ($a['mode'] & 0170000) === ($b['mode'] & 0170000);
    }
}
