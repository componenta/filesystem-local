<?php

declare(strict_types=1);

namespace Componenta\Filesystem\Local;

use Componenta\Filesystem\StoragePath;
use Componenta\Filesystem\Exception\{EntryAlreadyExistsException, InvalidOperationException, InvalidPathException, ReadException, WriteException};
use Componenta\Filesystem\Local\Exception\{MutationCleanupException, PartialDirectoryDeletionException, UnsafeEntryException};

/** @internal Runs entirely under LocalMutation's exclusive topology barrier. */
final readonly class LocalTreeMutation
{
    public function __construct(private LocalNamespace $namespace, private FilePublicationMode $publicationMode) {}

    /** @return list<array{StoragePath, string, bool}> Parent-before-child plan. */
    private function plan(StoragePath $source): array
    {
        [$native, $stat] = $this->namespace->requireEntry($source, true);
        $plan = [[$source, $native, true]];
        $seen = [$stat['ino'] => true];
        for ($i = 0; $i < count($plan); ++$i) {
            [$path, $native, $directory] = $plan[$i];
            if (!$directory) continue;
            foreach ($this->namespace->names($native) as $name) {
                // Unlike ordinary listing, never hide staging remnants in a tree mutation.
                if (str_starts_with($name, LocalNamespace::STAGING_PREFIX)) {
                    throw new UnsafeEntryException('Tree contains reserved staging entries.');
                }
                $child = $path->join($name);
                $entry = $this->namespace->lookup($child);
                if ($entry === null) throw new ReadException('Tree entry disappeared during preflight.');
                [$childNative, $childStat] = $entry;
                $isDirectory = ($childStat['mode'] & 0170000) === 0040000;
                if ($isDirectory) {
                    if (isset($seen[$childStat['ino']])) throw new UnsafeEntryException('Tree contains an aliased directory.');
                    $seen[$childStat['ino']] = true;
                }
                $plan[] = [$child, $childNative, $isDirectory];
            }
        }
        return $plan;
    }

    /** @return array{string, list<array{StoragePath, string, bool}>} */
    private function transferPlan(StoragePath $source, StoragePath $destination): array
    {
        if ($source->isRoot || $destination->isRoot || $source->equals($destination) || $source->isAncestorOf($destination)) {
            throw new InvalidOperationException('Invalid directory transfer destination.');
        }
        $this->namespace->requireEntry($source, true);
        [$target, $existing] = $this->namespace->target($destination);
        if ($existing !== null) throw new EntryAlreadyExistsException('Destination already exists.');
        $plan = $this->plan($source);
        foreach ($plan as [$path]) {
            $suffix = substr($path->value, strlen($source->value));
            $this->namespace->nativePath(new StoragePath($destination->value . $suffix));
        }
        return [$target, $plan];
    }

    public function copy(StoragePath $source, StoragePath $destination): void
    {
        [$target, $plan] = $this->transferPlan($source, $destination);
        $container = LocalStaging::pathFor($target);
        $stage = $container . '/' . LocalStaging::PAYLOAD;
        // Preflight the actual staging paths as well as the final logical paths.
        $targets = [];
        foreach ($plan as [$path]) {
            $native = $stage . substr($path->value, strlen($source->value));
            if (strlen($native) > 4095) throw new InvalidPathException('Staging path exceeds Linux pathname limit.');
            $targets[] = $native;
        }
        LocalStaging::create($container);
        $created = [];
        $published = false;
        $failure = null;
        try {
            foreach ($plan as $i => [$path, , $directory]) {
                $native = $targets[$i];
                if ($directory) {
                    if (!@mkdir($native, 0700)) throw new WriteException('Cannot create staged directory.');
                    $created[] = [$native, true];
                    if (!@chmod($native, 0700)) throw new WriteException('Cannot set staged directory permissions.');
                } else {
                    $output = @fopen($native, 'x+b');
                    if ($output === false) throw new WriteException('Cannot create staged file.');
                    $created[] = [$native, false];
                    $this->copyFile($path, $native, $output);
                }
            }
            if ($this->publicationMode === FilePublicationMode::Synced) {
                for ($i = count($created) - 1; $i >= 0; --$i) {
                    if ($created[$i][1]) LocalSync::directory($created[$i][0], false);
                }
            }
            if (!@rename($stage, $target)) throw new WriteException('Cannot publish staged directory tree.');
            $published = true;
            if ($this->publicationMode === FilePublicationMode::Synced) LocalSync::directory($container, true);
        } catch (\Throwable $e) {
            $failure = $e;
            throw $e;
        } finally {
            if (!$published) self::cleanup($created, $failure);
            LocalStaging::finish($container, $published, $failure);
        }
        if ($this->publicationMode === FilePublicationMode::Synced) LocalSync::directory(dirname($target), true);
    }

    /** @param resource $output */
    private function copyFile(StoragePath $source, string $target, $output): void
    {
        $failure = null;
        try {
            if (!@chmod($target, 0600)) throw new WriteException('Cannot set staged file permissions.');
            $input = $this->namespace->open($source);
            $readFailure = null;
            try {
                $stat = fstat($input);
                if ($stat === false) throw new ReadException('Cannot inspect source file.');
                $copied = @stream_copy_to_stream($input, $output);
                // Native optimized copying can reach the expected size without setting EOF.
                if ($copied === false || $copied !== $stat['size'] || @fread($input, 1) !== '' || !feof($input)) {
                    throw new WriteException('Cannot copy the complete source file.');
                }
                if (!@fflush($output)) throw new WriteException('Cannot flush copied file.');
                if ($this->publicationMode === FilePublicationMode::Synced) LocalSync::resource($output, false);
            } catch (\Throwable $e) {
                $readFailure = $e;
                throw $e;
            } finally {
                LocalSync::close($input, false, $readFailure);
            }
        } catch (\Throwable $e) {
            $failure = $e;
            throw $e;
        } finally {
            LocalSync::close($output, false, $failure);
        }
    }

    /** @param list<array{string, bool}> $created */
    private static function cleanup(array $created, ?\Throwable $failure): void
    {
        $cleanup = null;
        for ($i = count($created) - 1; $i >= 0; --$i) {
            [$native, $directory] = $created[$i];
            try {
                if (!($directory ? @rmdir($native) : @unlink($native))) throw new WriteException('Cannot remove staged tree entry.');
            } catch (\Throwable $e) {
                $cleanup ??= $e;
            }
        }
        if ($cleanup !== null) throw new MutationCleanupException(false, $failure, $cleanup);
    }

    public function move(StoragePath $source, StoragePath $destination): void
    {
        [$target, $plan] = $this->transferPlan($source, $destination);
        if (!@rename($plan[0][1], $target)) throw new WriteException('Cannot move local directory.');
        if ($this->publicationMode === FilePublicationMode::Synced) {
            LocalSync::afterMove($this->namespace, $source, $destination, true);
        }
    }

    public function delete(StoragePath $source): void
    {
        if ($source->isRoot) throw new InvalidOperationException('Cannot delete storage root.');
        if ($this->namespace->lookup($source) === null) return;
        $plan = $this->plan($source);
        $removed = 0;
        for ($i = count($plan) - 1; $i >= 0; --$i) {
            [$path, $native, $directory] = $plan[$i];
            try {
                if (!($directory ? @rmdir($native) : @unlink($native))) throw new WriteException('Cannot remove tree entry.');
                ++$removed;
            } catch (\Throwable $failure) {
                if ($removed === 0) throw $failure;
                throw new PartialDirectoryDeletionException($removed, $path, $failure);
            }
            if ($this->publicationMode === FilePublicationMode::Synced) {
                $parent = $path->parent ?? throw new \LogicException('Cannot delete the storage root.');
                LocalSync::namespaceDirectory($this->namespace, $parent, $removed, $i === 0);
            }
        }
    }
}
