<?php

declare(strict_types=1);

use Componenta\Filesystem\Local\{FileMutationLockMode,StreamWriteMode,WritableLocalFilesystem};
use Componenta\Filesystem\Local\Tests\NativeStream;

require dirname(__DIR__).'/tests/bootstrap.php';
require __DIR__.'/workload-data.php';

[$root,$modeName,$streamModeName,$path,$worker,$rounds,$delay]=array_slice($argv,1);
$mode=constant(FileMutationLockMode::class.'::'.$modeName);
$streamMode=constant(StreamWriteMode::class.'::'.$streamModeName);
$fs=new WritableLocalFilesystem($root,$factories[0],lockWaitMilliseconds:15000,fileMutationLockMode:$mode);
$file=$fs->file($path);
echo "ready\n";fflush(STDOUT);
if(fgets(STDIN)!=="go\n")throw new RuntimeException('Unexpected benchmark barrier.');
for($i=0;$i<(int)$rounds;++$i){
    $payload=workloadPayload((int)$worker,$i);
    $resource=fopen('php://temp','w+b');
    if($resource===false||fwrite($resource,$payload)!==strlen($payload)||!rewind($resource))throw new RuntimeException('Cannot initialize benchmark stream.');
    $stream=new class($resource,(int)$delay) extends NativeStream{
        public function __construct($resource,private readonly int $delay){parent::__construct($resource);}
        public function read(int $length):string{
            if($this->delay>0)usleep($this->delay);
            return parent::read($length);
        }
    };
    try{$file->writeStream($stream,strlen($payload),streamMode:$streamMode);}
    finally{$stream->close();}
}
echo "done\n";fflush(STDOUT);
