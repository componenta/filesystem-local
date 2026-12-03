<?php

declare(strict_types=1);

use Componenta\Filesystem\Local\{FileMutationLockMode, FilePublicationMode, WritableLocalFilesystem};
use Componenta\Filesystem\WriteMode;

require __DIR__.'/bootstrap.php';

$mode=constant(FileMutationLockMode::class.'::'.$argv[2]);
$publication=constant(FilePublicationMode::class.'::'.$argv[3]);
$storage=new WritableLocalFilesystem($argv[1],$factories[0],publicationMode:$publication,fileMutationLockMode:$mode);
$file=$storage->file('work/data');
echo "ready\n";fflush(STDOUT);
while(($line=fgets(STDIN))!==false){
    if($line==="stop\n"){echo "stopped\n";fflush(STDOUT);exit(0);}
    if(preg_match('/\Awrite ([1-9][0-9]*)\n\z/D',$line,$m)!==1)throw new RuntimeException('Unexpected writer command.');
    $version=(int)$m[1];
    // Distinct prefix/suffix and body: mixed versions cannot compare equal.
    $bytes=pack('N',$version).str_repeat(chr($version%251),65536+$version).pack('N',~$version);
    $file->writeWithMode($bytes,WriteMode::Replace);
    echo "written ".$version."\n";fflush(STDOUT);
}
throw new RuntimeException('Parent disconnected before stopping writer.');
