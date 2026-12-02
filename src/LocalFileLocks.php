<?php

declare(strict_types=1);

namespace Componenta\Filesystem\Local;

use Componenta\Filesystem\StoragePath;
use Componenta\Filesystem\Exception\{InvalidPathException, WriteException};
use Componenta\Filesystem\Local\Exception\{MutationCleanupException, UnsafeEntryException};

/** @internal A fixed private pool of stable lock inodes. Never unlink individual slots. */
final class LocalFileLocks
{
    public const string NAME = LocalNamespace::STAGING_PREFIX . 'locks-v1';
    private const string MARKER = 'protocol';
    private const string SIGNATURE = "componenta/filesystem-local file locks v1:256:sha256-prefix-2\n";
    private const int COUNT = 256;

    public static function stripe(StoragePath $path): string
    {
        return 'slot-' . substr(hash('sha256', $path->value), 0, 2);
    }

    /** @return array{string, array<string|int, int>}|null */
    public static function inspect(LocalNamespace $namespace, string $root, int $device): ?array
    {
        $directory = $root . '/' . self::NAME;
        clearstatcache(true, $directory);
        $stat = @lstat($directory);
        if ($stat === false) {
            foreach ($namespace->names($root) as $name) {
                if ($name === self::NAME) throw new UnsafeEntryException('Cannot inspect the file lock pool.');
            }
            return null;
        }
        if ($stat['dev'] !== $device || ($stat['mode'] & 0177777) !== 0040700) {
            throw new UnsafeEntryException('Unsafe file lock pool directory.');
        }
        $marker = $directory . '/' . self::MARKER;
        $metadata = self::regular($marker, $stat, strlen(self::SIGNATURE));
        if (@file_get_contents($marker, false, null, 0, $metadata['size'] + 1) !== self::SIGNATURE) {
            throw new UnsafeEntryException('Unrecognized file lock pool protocol.');
        }
        return [$directory, $stat];
    }

    /** @param array<string|int, int> $directory
     * @return array<string|int, int>
     */
    private static function regular(string $native, array $directory, int $size): array
    {
        clearstatcache(true, $native);
        $stat = @lstat($native);
        if ($stat === false || $stat['dev'] !== $directory['dev'] || $stat['uid'] !== $directory['uid']
            || ($stat['mode'] & 0177777) !== 0100600 || $stat['nlink'] !== 1 || $stat['size'] !== $size) {
            throw new UnsafeEntryException('Invalid or missing file lock pool entry.');
        }
        return $stat;
    }

    /** @param array{string, array<string|int, int>} $pool
     * @return array{string, array<string|int, int>}
     */
    public static function entry(array $pool, string $slot): array
    {
        [$directory, $stat] = $pool;
        $native = $directory . '/' . $slot;
        return [$native, self::regular($native, $stat, 0)];
    }

    /** Provision once under the exclusive root lock, with atomic directory publication. */
    public static function create(string $root): void
    {
        $target = $root . '/' . self::NAME;
        $container = LocalStaging::pathFor($target);
        $payload = $container . '/' . LocalStaging::PAYLOAD;
        if (strlen($payload . '/protocol') > 4095) throw new InvalidPathException('Lock pool staging path is too long.');
        LocalStaging::create($container);
        $created = [];
        $directoryCreated = false;
        $published = false;
        $failure = null;
        try {
            if (!@mkdir($payload, 0700)) throw new WriteException('Cannot create staged file lock pool.');
            $directoryCreated = true;
            if (!@chmod($payload, 0700)) throw new WriteException('Cannot secure file lock pool.');
            for ($i = 0; $i < self::COUNT; ++$i) {
                self::createEntry($payload . '/slot-' . sprintf('%02x', $i), '', $created);
            }
            self::createEntry($payload . '/' . self::MARKER, self::SIGNATURE, $created);
            if (!@rename($payload, $target)) throw new WriteException('Cannot publish file lock pool.');
            $published = true;
        } catch (\Throwable $e) {
            $failure = $e;
            throw $e;
        } finally {
            if (!$published) {
                $cleanup = null;
                foreach (array_reverse($created) as $file) {
                    try {
                        if (!@unlink($file)) throw new WriteException('Cannot remove staged lock entry.');
                    } catch (\Throwable $e) { $cleanup ??= $e; }
                }
                if ($directoryCreated) {
                    try {
                        if (!@rmdir($payload)) throw new WriteException('Cannot remove staged lock pool.');
                    } catch (\Throwable $e) { $cleanup ??= $e; }
                }
                if ($cleanup !== null) throw new MutationCleanupException(false, $failure, $cleanup);
            }
            LocalStaging::finish($container, $published, $failure);
        }
    }

    /** @param list<string> $created */
    private static function createEntry(string $path, string $content, array &$created): void
    {
        $handle = @fopen($path, 'xb');
        if ($handle === false) throw new WriteException('Cannot create lock pool entry.');
        $created[] = $path;
        $failure = null;
        try {
            if (!@chmod($path, 0600)) throw new WriteException('Cannot secure lock pool entry.');
            if ($content !== '' && (@fwrite($handle, $content) !== strlen($content) || !@fflush($handle))) {
                throw new WriteException('Cannot write lock pool protocol marker.');
            }
        } catch (\Throwable $e) {
            $failure = $e;
            throw $e;
        } finally { LocalSync::close($handle, false, $failure); }
    }
}
