<?php

declare(strict_types=1);

namespace Componenta\Filesystem\Local;

use Componenta\Filesystem\Exception\{InvalidPathException, WriteException};
use Componenta\Filesystem\Local\Exception\MutationCleanupException;

use function dirname;
use function preg_match;

/** @internal Versioned private container; marker is never part of published content. */
final class LocalStaging
{
    public const string PREFIX = LocalNamespace::STAGING_PREFIX . 'v1-';
    public const string MARKER = 'owner';
    public const string PAYLOAD = 'data';

    public static function marker(string $name): string
    {
        return "componenta/filesystem-local staging v1\n" . $name . "\n";
    }

    public static function isName(string $name): bool
    {
        return preg_match('/\A' . preg_quote(self::PREFIX, '/') . '[a-f0-9]{32}\z/D', $name) === 1;
    }

    public static function pathFor(string $target): string
    {
        $path = dirname($target) . '/' . self::PREFIX . bin2hex(random_bytes(16));
        if (strlen($path . '/' . self::MARKER) > 4095) throw new InvalidPathException('Staging path exceeds Linux pathname limit.');
        return $path;
    }

    public static function create(string $path): void
    {
        if (!@mkdir($path, 0700)) throw new WriteException('Cannot create private staging container.');
        $marker = $path . '/' . self::MARKER;
        $created = false;
        $handle = null;
        try {
            if (!@chmod($path, 0700)) throw new WriteException('Cannot secure staging container.');
            $handle = @fopen($marker, 'xb');
            if ($handle === false) throw new WriteException('Cannot create staging marker.');
            $created = true;
            if (!@chmod($marker, 0600)) throw new WriteException('Cannot secure staging marker.');
            $bytes = self::marker(basename($path));
            if (@fwrite($handle, $bytes) !== strlen($bytes) || !@fflush($handle)) throw new WriteException('Cannot write staging marker.');
            if (!@fclose($handle)) throw new WriteException('Cannot close staging marker.');
            $handle = null;
        } catch (\Throwable $failure) {
            $cleanup = null;
            foreach ([
                static fn(): bool => !is_resource($handle) || @fclose($handle),
                static fn(): bool => !$created || @unlink($marker),
                static fn(): bool => @rmdir($path),
            ] as $remove) {
                try {
                    if (!$remove()) throw new WriteException('Cannot clean incomplete staging container.');
                } catch (\Throwable $error) { $cleanup ??= $error; }
            }
            if ($cleanup !== null) throw new MutationCleanupException(false, $failure, $cleanup);
            throw $failure;
        }
    }

    /** Keep the marker until all payload entries have been removed or published. */
    public static function finish(string $path, ?bool $published, ?\Throwable $failure): void
    {
        try {
            $names = @scandir($path);
            if ($names !== ['.', '..', self::MARKER]) throw new WriteException('Staging container is not ready for removal.');
            if (!@unlink($path . '/' . self::MARKER) || !@rmdir($path)) throw new WriteException('Cannot remove staging container.');
        } catch (\Throwable $cleanup) {
            throw new MutationCleanupException($published, $failure, $cleanup);
        }
    }
}
