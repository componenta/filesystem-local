<?php

declare(strict_types=1);

use Componenta\Filesystem\{StoragePath, WriteMode, WritableFileInterface};
use Componenta\Filesystem\Exception\{DirectoryNotEmptyException, EntryAlreadyExistsException, EntryNotFoundException, EntryTypeMismatchException, InvalidOperationException, InvalidPathException, SizeLimitExceededException, WriteException};
use Componenta\Filesystem\Local\{LocalFilesystem, WritableLocalFilesystem};
use Componenta\Filesystem\Local\Exception\{MutationBusyException, UnsafeEntryException};
use Componenta\Filesystem\Local\Tests\{NativeStream, NativeStreamFactory};

require __DIR__.'/bootstrap.php';
$core=(new ReflectionClass(StoragePath::class))->getFileName();
if ($core === false) throw new RuntimeException('Core source not found.');
require dirname($core,2).'/tests/Contract/WritableFilesystemContract.php';
$checks=0;
$base=sys_get_temp_dir().'/componenta-write-'.bin2hex(random_bytes(12)); mkdir($base,0700); $root=$base.'/root'; mkdir($root,0700);
try {
    foreach ($factories as $factory) {
        $fs=new WritableLocalFilesystem($root,$factory);
        $ro=new LocalFilesystem($root,$factory);
        $contractRoot=$base.'/contract';mkdir($contractRoot,0700);
        try {
            \Componenta\Filesystem\Tests\Contract\WritableFilesystemContract::verify(static fn()=>new WritableLocalFilesystem($contractRoot,$factory),same(...),fails(...));
        } finally {removeTree($contractRoot);}
        fails(Error::class,static fn()=>clone $fs);
        fails(InvalidOperationException::class,static fn()=>serialize($fs));
        $f=$fs->file('f');
        same(true,$f instanceof WritableFileInterface); same(false,$ro->file('f') instanceof WritableFileInterface);
        same(false,$f->exists()); same(true,$f->parent instanceof \Componenta\Filesystem\Local\WritableLocalDirectory);
        fails(EntryNotFoundException::class,static fn()=>$f->writeWithMode('no',WriteMode::Replace));
        $f->writeWithMode("a\0b",WriteMode::Create); same("a\0b",$f->read());
        fails(EntryAlreadyExistsException::class,static fn()=>$f->writeWithMode('no',WriteMode::Create)); same("a\0b",$f->read());
        $old=$f->readStream(); $f->writeWithMode('replacement',WriteMode::Replace); same("a\0b",$old->getContents());$old->close(); same('replacement',$ro->file('f')->read());
        clearstatcache(true,$root.'/f'); same(0600,fileperms($root.'/f')&0777);
        $input=$factory->createStream('prefix-data');$input->seek(7);$f->writeStream($input,4);same('data',$f->read());same(true,$input->isReadable());same(11,$input->tell());$input->close();
        $input=$factory->createStream(str_repeat('x',131073));fails(SizeLimitExceededException::class,static fn()=>$f->writeStream($input,131072));same('data',$f->read());same(true,$input->isReadable());$input->close();
        $input=$factory->createStream('');$input->close();fails(WriteException::class,static fn()=>$f->writeStream($input));same('data',$f->read());
        // A PSR-7 implementation may fail during EOF inspection after a full staged block.
        $faulty = new class($factory->createStream(str_repeat('x', 131072))->detach()) extends NativeStream {
            private int $eofCalls = 0;
            public function eof(): bool
            {
                if (++$this->eofCalls === 2) throw new RuntimeException('Injected EOF inspection failure.');
                return parent::eof();
            }
        };
        try {
            $failure = fails(WriteException::class, static fn() => $f->writeStream($faulty));
            same('Injected EOF inspection failure.', $failure->getPrevious()?->getMessage());
            same('data', $f->read()); same(true, $faulty->isReadable()); same(65536, $faulty->tell());
        } finally { $faulty->close(); }
        same(['.','..','f'],scandir($root));
        $f->append("\0tail");same("data\0tail",$f->read());
        $missing=$fs->file('empty');$missing->append('');same('',$missing->read());$missing->delete();
        fails(InvalidOperationException::class,static fn()=>$f->copyTo($f->path));fails(InvalidOperationException::class,static fn()=>$f->moveTo($f->path));
        $copy=$f->copyTo(new StoragePath('copy'));same($f->read(),$copy->read());fails(EntryAlreadyExistsException::class,static fn()=>$f->copyTo(new StoragePath('copy')));
        $moved=$copy->moveTo(new StoragePath('moved'));same(false,$copy->exists());same($f->read(),$moved->read());fails(EntryAlreadyExistsException::class,static fn()=>$moved->moveTo(new StoragePath('f')));$moved->delete();$moved->delete();
        $fs->directory('a/b')->create(true);same(true,$fs->directory('a/b')->exists());$fs->directory('a/b')->create();$fs->root->create();
        fails(DirectoryNotEmptyException::class,static fn()=>$fs->directory('a')->delete());fails(InvalidOperationException::class,static fn()=>$fs->root->delete());
        fails(EntryTypeMismatchException::class,static fn()=>$fs->file('a')->write('wrong'));fails(EntryTypeMismatchException::class,static fn()=>$fs->directory('f')->create());
        fails(EntryNotFoundException::class,static fn()=>$fs->file('no/f')->write('wrong'));fails(EntryNotFoundException::class,static fn()=>$fs->directory('no/b')->create());
        $fs->directory('a/b')->delete();$fs->directory('a')->delete();$fs->directory('a')->delete();
        $lock=fopen($root,'rb');same(true,flock($lock,LOCK_EX|LOCK_NB));
        try { fails(MutationBusyException::class,static fn()=>(new WritableLocalFilesystem($root,$factory))->file('f')->write('blocked'));same("data\0tail",$f->read()); } finally {fclose($lock);}
        $f->write('released');same('released',$f->read());
        // A separate process holds the identical root-inode lock.
        if (function_exists('proc_open')) {
            $process=proc_open([PHP_BINARY,'-r','$h=fopen($argv[1],"rb");if(!flock($h,LOCK_EX|LOCK_NB))exit(2);echo "ready\n";fflush(STDOUT);fgets(STDIN);',$root],[['pipe','r'],['pipe','w'],['pipe','w']],$pipes);
            if (!is_resource($process)) throw new RuntimeException('Cannot start lock test');
            try { same("ready\n",fgets($pipes[1]));fails(MutationBusyException::class,static fn()=>$f->delete());same('released',$f->read()); }
            finally { fwrite($pipes[0],"stop\n");foreach($pipes as $pipe)fclose($pipe);same(0,proc_close($process)); }
        }
        if (function_exists('proc_open')) {
            $workers=[];
            try {
                foreach (['first','second'] as $value) {
                    $child=proc_open([PHP_BINARY,__DIR__.'/create-worker.php',$root,$value],[['pipe','r'],['pipe','w'],['pipe','w']],$channels);
                    if (!is_resource($child)) throw new RuntimeException('Cannot start create-race worker.');
                    $workers[]=[$child,$channels,$value];
                    stream_set_timeout($channels[1],5);
                    same("ready\n",fgets($channels[1]));
                }
                foreach($workers as [,$channels]){fwrite($channels[0],"go\n");fflush($channels[0]);}
                $outcomes=[];$winner=null;
                foreach($workers as [,$channels,$value]){
                    $outcome=fgets($channels[1]);$outcomes[]=$outcome;
                    if($outcome==="created\n")$winner=$value;
                }
                sort($outcomes,SORT_STRING);same(["created\n","exists\n"],$outcomes);same($winner,$fs->file('race')->read());$fs->file('race')->delete();
            } finally {
                foreach($workers as [$child,$channels]){foreach($channels as $channel)fclose($channel);if(proc_get_status($child)['running'])proc_terminate($child);proc_close($child);}
            }
        }
        $f->delete();same(false,$f->exists());
        mkdir($root.'/.componenta-tmp-orphan',0700);same([],paths($ro->root));fails(InvalidPathException::class,static fn()=>$fs->directory('.componenta-tmp-orphan')->exists());rmdir($root.'/.componenta-tmp-orphan');
        file_put_contents($base.'/outside','secret');symlink($base.'/outside',$root.'/link');fails(UnsafeEntryException::class,static fn()=>$fs->file('link')->write('oops'));fails(UnsafeEntryException::class,static fn()=>$fs->file('link')->delete());same('secret',file_get_contents($base.'/outside'));unlink($root.'/link');
        link($base.'/outside',$root.'/hard');fails(UnsafeEntryException::class,static fn()=>$fs->file('hard')->write('oops'));fails(UnsafeEntryException::class,static fn()=>$fs->file('hard')->delete());unlink($root.'/hard');
        if(function_exists('posix_mkfifo')){posix_mkfifo($root.'/fifo',0600);fails(UnsafeEntryException::class,static fn()=>$fs->file('fifo')->write('oops'));unlink($root.'/fifo');}
        if(function_exists('posix_geteuid')&&posix_geteuid()!==0){
            mkdir($root.'/restricted',0700);file_put_contents($root.'/restricted/f','old');chmod($root.'/restricted',0500);
            try {fails(WriteException::class,static fn()=>$fs->file('restricted/f')->write('new'));same('old',$fs->file('restricted/f')->read());} finally {chmod($root.'/restricted',0700);unlink($root.'/restricted/f');rmdir($root.'/restricted');}
        }
        same(['.','..'],scandir($root));
    }
    printf("PASS writable local: %d checks (%d stream factory variants)\n",$checks,count($factories));
} finally { removeTree($base); }
