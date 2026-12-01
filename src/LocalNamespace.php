<?php

declare(strict_types=1);

namespace Componenta\Filesystem\Local;

use Componenta\Filesystem\StoragePath;
use Componenta\Filesystem\Exception\{EntryNotFoundException, EntryTypeMismatchException, InvalidPathException, ReadException};
use Componenta\Filesystem\Local\Exception\UnsafeEntryException;

/** @internal Trusted Linux namespace. Not a security sandbox against concurrent hostile renames. */
final class LocalNamespace
{
    private const int MASK = 0170000;
    private const int DIRECTORY = 0040000;
    private const int FILE = 0100000;
    private readonly string $root;
    private readonly int $device;
    private readonly int $inode;

    public function __construct(string $root)
    {
        if (PHP_OS_FAMILY !== 'Linux') throw new \InvalidArgumentException('Local adapter currently supports Linux only.');
        if (!str_starts_with($root, '/') || str_contains($root, "\0")) throw new InvalidPathException('An absolute Linux root is required.');
        clearstatcache(true);
        $canonical = realpath($root);
        if ($canonical === false || $canonical === '/') throw new InvalidPathException('Root must be an existing dedicated directory.');
        $stat = @lstat($canonical);
        if ($stat === false || self::kind($stat) !== self::DIRECTORY) throw new InvalidPathException('Root must be a directory.');
        $this->root = $canonical;
        $this->device = $stat['dev'];
        $this->inode = $stat['ino'];
    }

    /** @param array<string|int, int> $stat */
    private static function kind(array $stat): int { return $stat['mode'] & self::MASK; }

    /** @param array<string|int, int> $a @param array<string|int, int> $b */
    private static function sameEntry(array $a, array $b): bool { return $a['dev'] === $b['dev'] && $a['ino'] === $b['ino']; }

    /** @return array<string|int, int> */
    private function rootStat(): array
    {
        clearstatcache(true);
        $stat = @lstat($this->root);
        if ($stat === false || self::kind($stat) !== self::DIRECTORY || $stat['dev'] !== $this->device || $stat['ino'] !== $this->inode || realpath($this->root) !== $this->root) {
            throw new UnsafeEntryException('Configured storage root disappeared or changed identity.');
        }
        return $stat;
    }

    /**
     * Validate every native component before access. If lstat fails, prove absence by
     * enumerating the already verified parent rather than masking permission or I/O errors.
     * @return array{string, array<string|int, int>}|null
     */
    private function lookup(StoragePath $path): ?array
    {
        $stat = $this->rootStat();
        $native = $this->root;
        if ($path->isRoot) return [$native, $stat];
        if (strlen($native) + 1 + strlen($path->value) > 4095) throw new InvalidPathException('Native path exceeds Linux pathname limit.');
        $segments = explode('/', $path->value);
        foreach ($segments as $segment) if (strlen($segment) > 255) throw new InvalidPathException('Native component exceeds 255 bytes.');
        foreach ($segments as $segment) {
            if (self::kind($stat) !== self::DIRECTORY) return null;
            $parent = $native;
            $native .= '/' . $segment;
            clearstatcache(true, $native);
            $stat = @lstat($native);
            if ($stat === false) {
                foreach ($this->names($parent) as $name) {
                    if ($name === $segment) throw new ReadException('Cannot inspect an existing native entry.');
                }
                return null;
            }
            $kind = self::kind($stat);
            if ($kind !== self::DIRECTORY && $kind !== self::FILE) throw new UnsafeEntryException('Symbolic links and special filesystem entries are not supported.');
            // Avoid exposing files that already have multiple native names.
            if ($kind === self::FILE && $stat['nlink'] !== 1) throw new UnsafeEntryException('Hard-linked files are not supported.');
        }
        return [$native, $stat];
    }

    /** @return array{string, array<string|int, int>} */
    private function requireEntry(StoragePath $path, bool $directory): array
    {
        $entry = $this->lookup($path);
        if ($entry === null) throw new EntryNotFoundException('Storage entry does not exist.');
        if (self::kind($entry[1]) !== ($directory ? self::DIRECTORY : self::FILE)) throw new EntryTypeMismatchException('Unexpected storage entry kind.');
        return $entry;
    }

    public function exists(StoragePath $path, bool $directory): bool
    {
        $entry = $this->lookup($path);
        return $entry !== null && self::kind($entry[1]) === ($directory ? self::DIRECTORY : self::FILE);
    }

    public function fileSize(StoragePath $path): int { return $this->requireEntry($path, false)[1]['size']; }

    /** @return resource Fresh binary read-only handle; caller owns it. */
    public function open(StoragePath $path)
    {
        [$native, $before] = $this->requireEntry($path, false);
        $handle = @fopen($native, 'rb');
        if ($handle === false) throw new ReadException('Unable to open local file.');
        try {
            $actual = fstat($handle);
            [, $after] = $this->requireEntry($path, false);
            if ($actual === false || self::kind($actual) !== self::FILE || $actual['nlink'] !== 1 || !self::sameEntry($before, $actual) || !self::sameEntry($after, $actual)) {
                throw new UnsafeEntryException('Native file identity changed during open.');
            }
        } catch (\Throwable $e) {
            fclose($handle);
            throw $e;
        }
        return $handle;
    }

    /** @return \Generator<int, string> */
    private function names(string $native): \Generator
    {
        $handle = @opendir($native);
        if ($handle === false) throw new ReadException('Unable to enumerate native directory.');
        try {
            // Do not suppress errors from readdir. PHP's false result denotes EOF;
            // convert diagnostics to explicit failures even without an application handler.
            while (true) {
                set_error_handler(static function (int $severity, string $message): never { throw new ReadException('Native directory enumeration failed.'); }, E_WARNING);
                try { $name = readdir($handle); } finally { restore_error_handler(); }
                if ($name === false) break;
                if ($name !== '.' && $name !== '..') yield $name;
            }
        } finally { closedir($handle); }
    }

    /** @return \Generator<int, array{StoragePath, bool}> */
    public function children(StoragePath $path): \Generator
    {
        [$native] = $this->requireEntry($path, true);
        foreach ($this->names($native) as $name) {
            $child = $path->join($name);
            $entry = $this->lookup($child);
            if ($entry === null) continue; // An entry may disappear between listing and inspection.
            yield [$child, self::kind($entry[1]) === self::DIRECTORY];
        }
    }
}
