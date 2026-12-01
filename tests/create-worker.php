<?php

declare(strict_types=1);

use Componenta\Filesystem\Exception\EntryAlreadyExistsException;
use Componenta\Filesystem\Local\Exception\MutationBusyException;
use Componenta\Filesystem\Local\WritableLocalFilesystem;
use Componenta\Filesystem\WriteMode;

require __DIR__.'/bootstrap.php';
$storage = new WritableLocalFilesystem($argv[1], $factories[0]);
$file = $storage->file('race');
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
