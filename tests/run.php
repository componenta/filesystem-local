<?php

declare(strict_types=1);

use Componenta\Filesystem\{DirectoryTraversalMode, FileReadMode, FilesystemEntryInterface, StoragePath, WritableFileInterface};
use Componenta\Filesystem\Exception\{EntryNotFoundException, EntryTypeMismatchException, InvalidOperationException, InvalidPathException, ReadException, SizeLimitExceededException};
use Componenta\Filesystem\Local\Exception\UnsafeEntryException;
use Componenta\Filesystem\Local\LocalFilesystem;
use Componenta\Filesystem\Local\Tests\{NativeStream, NativeStreamFactory};

error_reporting(E_ALL);
set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
    if (!(error_reporting() & $severity)) return false;
    throw new ErrorException($message, 0, $severity, $file, $line);
});
require getenv('COMPONENTA_TEST_AUTOLOAD') ?: dirname(__DIR__).'/vendor/autoload.php';
require __DIR__.'/NativeStreamFactory.php';
spl_autoload_register(static function (string $class): void {
    $prefix = 'Componenta\\Filesystem\\Local\\';
    if (!str_starts_with($class,$prefix)) return;
    $path = dirname(__DIR__).'/src/'.str_replace('\\','/',substr($class,strlen($prefix))).'.php';
    if (is_file($path)) require $path;
});
$checks=0;
function same(mixed $expected,mixed $actual): void { ++$GLOBALS['checks']; if($expected!==$actual)throw new RuntimeException(var_export([$expected,$actual],true)); }
function fails(string $type,callable $call): void { ++$GLOBALS['checks']; try{$call();}catch(Throwable $e){if($e instanceof $type)return;throw $e;}throw new RuntimeException('Expected '.$type); }
function paths(iterable $it): array { $result=array_map(static fn(FilesystemEntryInterface $entry)=>$entry->path->value,iterator_to_array($it,false));sort($result,SORT_STRING);return $result; }
function removeTree(string $path): void { if(is_link($path)||!is_dir($path)){unlink($path);return;} foreach(scandir($path) as $name){if($name!=='.'&&$name!=='..')removeTree($path.'/'.$name);}rmdir($path); }
$base=sys_get_temp_dir().'/componenta-local-'.bin2hex(random_bytes(12)); mkdir($base,0700); $root=$base.'/root'; mkdir($root,0700);
try {
    mkdir($root.'/a'); file_put_contents($root.'/a/f.txt',"a\r\n\nlast\0"); file_put_contents($root.'/0',''); file_put_contents($base.'/outside','secret');
    $factories=[new NativeStreamFactory()]; if(class_exists(GuzzleHttp\Psr7\HttpFactory::class))$factories[]=new GuzzleHttp\Psr7\HttpFactory();
    foreach($factories as $factory){
        $fs=new LocalFilesystem($root,$factory); $file=$fs->file('a/f.txt');
        same(true,$fs->root->exists()); same(true,$file->exists()); same(false,$file instanceof WritableFileInterface); same(false,$fs->file('missing/a')->exists()); same(false,$fs->directory('a/f.txt')->exists()); same(false,$fs->file('a')->exists()); same(false,$fs->file('a/f.txt/x')->exists());
        same("a\r\n\nlast\0",$file->read()); same(9,$file->metadata()->size); same("\nlast",$file->readRange(3,5)); same('',$file->readRange(100,5)); same('',$file->readRange(0,0)); same('', $fs->file('0')->read(0));
        same(["a\r\n","\n","last\0"],iterator_to_array($file,false)); same(str_split($file->read(),2),iterator_to_array($file->getIterator()->withMode(FileReadMode::Chunks)->withChunkSize(2),false));
        fails(SizeLimitExceededException::class,static fn()=>$file->read(8)); fails(SizeLimitExceededException::class,static fn()=>iterator_to_array($file->getIterator()->withMaxLineBytes(2))); fails(SizeLimitExceededException::class,static fn()=>iterator_to_array($file->getIterator()->withMaxBytes(0)));
        fails(EntryNotFoundException::class,static fn()=>$fs->file('missing')->read()); fails(EntryTypeMismatchException::class,static fn()=>$fs->file('a')->read());
        same(['0','a'],paths($fs->root)); same(['0','a','a/f.txt'],paths($fs->root->getIterator()->withMode(DirectoryTraversalMode::Recursive))); same(['0','a/f.txt'],paths($fs->root->getIterator()->withMode(DirectoryTraversalMode::Recursive)->files()));
        $one=$file->readStream();$two=$file->readStream();same('a',$one->read(1));same(0,$two->tell());same(false,$two->isWritable());$one->close();same($file->read(),$two->getContents());$two->close();
        $pending=$file->getIterator()->getIterator(); same(0,NativeStream::$openCount); $pending->rewind(); if($factory instanceof NativeStreamFactory)same(1,NativeStream::$openCount); unset($pending);same(0,NativeStream::$openCount);
        fails(Error::class,static fn()=>clone $fs);
        fails(InvalidOperationException::class,static fn()=>serialize($fs));
        fails(InvalidOperationException::class,static fn()=>serialize($file));
        // Static path attacks are denied, including links inside the root.
        symlink($base.'/outside',$root.'/link'); fails(UnsafeEntryException::class,static fn()=>$fs->file('link')->read()); fails(UnsafeEntryException::class,static fn()=>$fs->file('link')->exists()); fails(UnsafeEntryException::class,static fn()=>paths($fs->root)); unlink($root.'/link');
        symlink($base,$root.'/dir-link'); fails(UnsafeEntryException::class,static fn()=>$fs->file('dir-link/outside')->read()); unlink($root.'/dir-link');
        link($base.'/outside',$root.'/hard'); fails(UnsafeEntryException::class,static fn()=>$fs->file('hard')->read()); unlink($root.'/hard');
        if(function_exists('posix_mkfifo')){posix_mkfifo($root.'/fifo',0600);fails(UnsafeEntryException::class,static fn()=>$fs->file('fifo')->read());unlink($root.'/fifo');}
        fails(InvalidPathException::class,static fn()=>$fs->file('../outside')); fails(InvalidPathException::class,static fn()=>$fs->file(str_repeat('x',256))->exists());
        file_put_contents($root.'/bad:name','bad');fails(InvalidPathException::class,static fn()=>paths($fs->root));unlink($root.'/bad:name');
        rename($root,$base.'/old');mkdir($root,0700);fails(UnsafeEntryException::class,static fn()=>$file->exists());rmdir($root);rename($base.'/old',$root);
        if (function_exists('posix_geteuid') && posix_geteuid() !== 0) {
            mkdir($root.'/restricted',0700); file_put_contents($root.'/restricted/hidden','x');
            try {
                chmod($root.'/restricted',0000);
                fails(ReadException::class,static fn()=>$fs->file('restricted/hidden')->exists());
                fails(ReadException::class,static fn()=>$fs->file('restricted/missing')->exists());
                chmod($root.'/restricted',0400);
                fails(ReadException::class,static fn()=>$fs->file('restricted/hidden')->exists());
                same(false,$fs->file('restricted/missing')->exists());
            } finally { chmod($root.'/restricted',0700); unlink($root.'/restricted/hidden'); rmdir($root.'/restricted'); }
        }
        // Sparse 16 MiB file is traversed without materializing content.
        $handle=fopen($root.'/big','x+b');ftruncate($handle,16*1024*1024);fclose($handle);$total=0;$largest=0;
        foreach($fs->file('big')->getIterator()->withMode(FileReadMode::Chunks)->withChunkSize(65536) as $chunk){$total+=strlen($chunk);$largest=max($largest,strlen($chunk));}
        same(16*1024*1024,$total);same(65536,$largest);same(0,NativeStream::$openCount);unlink($root.'/big');
    }
    // A failing PSR-17 factory must not leak the already verified file descriptor.
    $fault = new class implements Psr\Http\Message\StreamFactoryInterface {
        public mixed $resource = null;
        public function createStream(string $content = ''): Psr\Http\Message\StreamInterface { throw new LogicException('Not used'); }
        public function createStreamFromFile(string $filename,string $mode='r'): Psr\Http\Message\StreamInterface { throw new LogicException('Not used'); }
        public function createStreamFromResource($resource): Psr\Http\Message\StreamInterface { $this->resource=$resource; throw new RuntimeException('Injected factory failure'); }
    };
    fails(ReadException::class,static fn()=>(new LocalFilesystem($root,$fault))->file('a/f.txt')->readStream());
    same(false,is_resource($fault->resource));
    if($checks<38)throw new RuntimeException('Incomplete suite');
    printf("PASS local: %d checks (%d stream factory variants)\n",$checks,count($factories));
} finally { removeTree($base); }
