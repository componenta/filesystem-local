<?php

declare(strict_types=1);

use Componenta\Filesystem\Local\WritableLocalFilesystem;
use Componenta\Filesystem\Local\Exception\MutationBusyException;

require __DIR__.'/bootstrap.php';
$base = sys_get_temp_dir().'/componenta-wait-'.bin2hex(random_bytes(12));
mkdir($base,0700);
try {
    foreach ($factories as $factory) {
        fails(InvalidArgumentException::class, static fn() => new WritableLocalFilesystem($base,$factory,lockWaitMilliseconds:-1));
        fails(InvalidArgumentException::class, static fn() => new WritableLocalFilesystem($base,$factory,lockWaitMilliseconds:PHP_INT_MAX));
        $fs = new WritableLocalFilesystem($base,$factory,lockWaitMilliseconds:25);
        $file = $fs->file('file'); $file->write('before');
        $lock = fopen($base,'rb'); same(true,flock($lock,LOCK_EX|LOCK_NB));
        try {
            $stream = $factory->createStream('after');
            $start = hrtime(true);
            fails(MutationBusyException::class,static fn() => $file->writeStream($stream));
            same(true,hrtime(true)-$start >= 25_000_000);
            same(0,$stream->tell()); same('before',$file->read()); $stream->close();
        } finally { fclose($lock); }
        $file->write('released'); same('released',$file->read());
        if (function_exists('proc_open')) {
            $p = proc_open([PHP_BINARY,'-r','$h=fopen($argv[1],"rb");if(!flock($h,LOCK_EX|LOCK_NB))exit(2);echo "ready\n";fflush(STDOUT);usleep(100000);fclose($h);',$base],[['pipe','r'],['pipe','w'],['pipe','w']],$pipes);
            if (!is_resource($p)) throw new RuntimeException('Cannot start lock test');
            try {
                stream_set_timeout($pipes[1],5); same("ready\n",fgets($pipes[1]));
                $waiting = new WritableLocalFilesystem($base,$factory,lockWaitMilliseconds:2000);
                $waiting->file('file')->write('acquired'); same('acquired',$file->read());
            } finally { foreach($pipes as $pipe) fclose($pipe); same(0,proc_close($p)); }
        }
        $file->delete();
    }
    printf("PASS lock wait: %d checks (%d stream factory variants)\n",$checks,count($factories));
} finally { removeTree($base); }
