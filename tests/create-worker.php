<?php

declare(strict_types=1);

use Componenta\Filesystem\Exception\EntryAlreadyExistsException;
use Componenta\Filesystem\Local\Exception\MutationBusyException;
use Componenta\Filesystem\Local\{FileMutationLockMode, WritableLocalFilesystem};
use Componenta\Filesystem\WriteMode;

require __DIR__.'/bootstrap.php';
$storage = new WritableLocalFilesystem($argv[1], $factories[0], fileMutationLockMode: match ($argv[4] ?? '') {
    'striped' => FileMutationLockMode::Striped,
    'hierarchical' => FileMutationLockMode::Hierarchical,
    default => FileMutationLockMode::PerDirectory,
});
$file = $storage->file($argv[3] ?? 'race');
echo "ready\n";
fflush(STDOUT);
if (fgets(STDIN) !== "go\n") exit(2);
for ($i=0; $i<1000; ++$i) {
    try {
        $file->writeWithMode($argv[2], WriteMode::Create);
        echo "created\n";
        exit(0);
    } catch (EntryAlreadyExistsException) {
        echo "exists\n";
        exit(0);
    } catch (MutationBusyException) {
        usleep(1000);
    }
}
exit(3);
