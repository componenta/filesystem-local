<?php

declare(strict_types=1);

namespace Componenta\Filesystem\Local;

use Componenta\Filesystem\StoragePath;
use Componenta\Filesystem\Exception\{ReadException, TraversalLimitExceededException, WriteException};
use Componenta\Filesystem\Local\Exception\{MutationCleanupException, UnsafeEntryException};

use function str_starts_with;

/** @internal Recovery runs under the exclusive root topology barrier. */
final readonly class LocalStagingRecovery
{
    public function __construct(private LocalNamespace $namespace) {}

    public function recover(StoragePath $parent, string $name, int $maxEntries): bool
    {
        if ($maxEntries < 1) throw new \InvalidArgumentException('Recovery entry budget must be positive.');
        // Do not infer ownership of legacy, malformed, or unmarked staging paths.
        if (!LocalStaging::isName($name)) throw new UnsafeEntryException('Unsupported staging name; manual inspection required.');
        [$directory, $parentStat] = $this->namespace->requireEntry($parent, true);
        $path = $directory . '/' . $name;
        clearstatcache(true, $path);
        $stat = @lstat($path);
        if ($stat === false) {
            if ($this->namespace->containsNativeName($directory, $name)) {
                throw new ReadException('Cannot inspect staging candidate.');
            }
            return false;
        }
        if ($stat['dev'] !== $parentStat['dev'] || ($stat['mode'] & 0177777) !== 0040700) {
            throw new UnsafeEntryException('Unverified staging container.');
        }
        $marker = $path . '/' . LocalStaging::MARKER;
        $signature = LocalStaging::marker($name);
        $markerStat = self::entry($marker, $stat);
        if (($markerStat['mode'] & 0177777) !== 0100600 || $markerStat['size'] !== strlen($signature)
            || @file_get_contents($marker, false, null, 0, strlen($signature) + 1) !== $signature) {
            throw new UnsafeEntryException('Staging marker is not verified.');
        }
        $plan = [];
        $seen = [$stat['ino'] => true];
        foreach ($this->namespace->names($path) as $child) {
            if ($child === LocalStaging::MARKER) continue;
            if ($child !== LocalStaging::PAYLOAD) throw new UnsafeEntryException('Unexpected staging container entry.');
            $this->add($plan, $seen, $path . '/' . $child, $stat, $maxEntries);
        }
        for ($i = 0; $i < count($plan); ++$i) {
            [$native, $isDirectory] = $plan[$i];
            if (!$isDirectory) continue;
            foreach ($this->namespace->names($native) as $child) {
                // Payload names have the same logical grammar as published files.
                if (str_starts_with($child, LocalNamespace::STAGING_PREFIX)) throw new UnsafeEntryException('Nested reserved staging entry.');
                new StoragePath($child);
                $this->add($plan, $seen, $native . '/' . $child, $stat, $maxEntries);
            }
        }
        // Validate the entire candidate before deleting anything. Marker stays
        // intact on a payload removal failure so recovery can be attempted again.
        $removed = 0;
        try {
            for ($i = count($plan) - 1; $i >= 0; --$i) {
                [$native, $isDirectory] = $plan[$i];
                if (!($isDirectory ? @rmdir($native) : @unlink($native))) throw new WriteException('Cannot remove staged payload entry.');
                ++$removed;
            }
        } catch (\Throwable $failure) {
            throw new MutationCleanupException($removed === 0 ? false : null, null, $failure);
        }
        LocalStaging::finish($path, null, null);
        return true;
    }

    /** @param array<string|int, int> $container
     * @return array<string|int, int>
     */
    private static function entry(string $native, array $container): array
    {
        clearstatcache(true, $native);
        $stat = @lstat($native);
        if ($stat === false || $stat['dev'] !== $container['dev'] || $stat['uid'] !== $container['uid']) {
            throw new UnsafeEntryException('Staging entry cannot be verified.');
        }
        $mode = $stat['mode'] & 0177777;
        if ($mode !== 0040700 && ($mode !== 0100600 || $stat['nlink'] !== 1)) {
            throw new UnsafeEntryException('Unsafe staging entry type or permissions.');
        }
        return $stat;
    }

    /** @param list<array{string, bool}> $plan
     * @param array<int, true> $seen
     * @param array<string|int, int> $container
     */
    private function add(array &$plan, array &$seen, string $native, array $container, int $limit): void
    {
        if (count($plan) >= $limit) throw new TraversalLimitExceededException('Staging recovery entry budget exceeded.');
        $stat = self::entry($native, $container);
        $directory = ($stat['mode'] & 0170000) === 0040000;
        if ($directory) {
            if (isset($seen[$stat['ino']])) throw new UnsafeEntryException('Aliased staging directory.');
            $seen[$stat['ino']] = true;
        }
        $plan[] = [$native, $directory];
    }
}
