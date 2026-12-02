<?php

declare(strict_types=1);

use Componenta\Filesystem\Exception\EntryAlreadyExistsException;
use Componenta\Filesystem\Local\{FileMutationLockMode, WritableLocalFilesystem};

require __DIR__.'/bootstrap.php';
$mode = match ($argv[2]) {
    'striped' => FileMutationLockMode::Striped,
    'hierarchical' => FileMutationLockMode::Hierarchical,
    default => FileMutationLockMode::PerDirectory,
};
$storage = new WritableLocalFilesystem($argv[1], $factories[0], lockWaitMilliseconds: 3000, fileMutationLockMode: $mode);
echo "ready\n"; fflush(STDOUT);
if (fgets(STDIN) !== "go\n") throw new RuntimeException('Unexpected worker signal.');
try {
    $directory = $storage->directory('race');
    $directory->createExclusive();
    echo "created\n";
} catch (EntryAlreadyExistsException) {
    echo "exists\n";
}
fflush(STDOUT);
