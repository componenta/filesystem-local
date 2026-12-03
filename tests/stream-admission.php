<?php

declare(strict_types=1);

use Componenta\Filesystem\Exception\ReadException;
use Componenta\Filesystem\Local\LocalFilesystem;
use Componenta\Filesystem\Local\Tests\NativeStream;
use Psr\Http\Message\{StreamFactoryInterface,StreamInterface};

require __DIR__.'/bootstrap.php';
$root=sys_get_temp_dir().'/componenta-stream-admission-'.bin2hex(random_bytes(12));
mkdir($root,0700);
file_put_contents($root.'/file',"x\n");
file_put_contents($root.'/empty','');
try{
    foreach($factories as $factory){
        $probe=new class($factory) implements StreamFactoryInterface {
            public string $mode='ok';
            public int $calls=0;
            public mixed $resource=null;
            public function __construct(private readonly StreamFactoryInterface $delegate){}
            public function createStream(string $content=''):StreamInterface{return $this->delegate->createStream($content);}
            public function createStreamFromFile(string $filename,string $mode='r'):StreamInterface{return $this->delegate->createStreamFromFile($filename,$mode);}
            public function createStreamFromResource($resource):StreamInterface{
                ++$this->calls;$this->resource=$resource;
                if($this->mode==='offset')fseek($resource,1);
                return new class($resource,$this->mode) extends NativeStream{
                    public function __construct($resource,private readonly string $mode){parent::__construct($resource);}
                    public function isReadable():bool{return $this->mode!=='unreadable'&&parent::isReadable();}
                    public function isSeekable():bool{return $this->mode!=='unseekable'&&parent::isSeekable();}
                    public function isWritable():bool{return $this->mode==='writable'||parent::isWritable();}
                };
            }
        };
        $fs=new LocalFilesystem($root,$probe);$file=$fs->file('file');
        // Exactly one of the PSR-7 admission conditions is violated.
        foreach(['unreadable','unseekable','writable','offset'] as $mode){
            $probe->mode=$mode;
            $error=fails(ReadException::class,static fn()=>$file->readStream());
            same('Expected a seekable read-only stream at byte zero.',$error->getMessage());
            same(false,is_resource($probe->resource));
            same(0,NativeStream::$openCount);
        }
        $probe->mode='ok';
        $before=$probe->calls;
        // Reject invalid parameters at the adapter boundary, not later in
        // StreamReader after opening a resource.
        foreach([
            static fn()=>$file->read(-1),
            static fn()=>$file->readRange(-1,1),
            static fn()=>$file->readRange(0,-1),
            static fn()=>$file->readChunks(0,null),
            static fn()=>$file->readChunks(1,-1),
            static fn()=>$file->readLines(0,null),
            static fn()=>$file->readLines(1,-1),
        ] as $operation){
            fails(InvalidArgumentException::class,$operation);
            same($before,$probe->calls);
        }
        // Neither the returned source cursor nor the facade may open the
        // native resource before iteration begins. Abandoning a suspended
        // read must release exactly its own resource.
        foreach ([
            static fn()=>$file->readChunks(1,2),
            static fn()=>$file->readLines(2,2),
            static fn()=>$file->getIterator()->withMode(\Componenta\Filesystem\FileReadMode::Chunks)->withChunkSize(1)->getIterator(),
        ] as $makeCursor) {
            $before=$probe->calls;
            $idle=$makeCursor();
            same($before,$probe->calls);
            unset($idle);
            same($before,$probe->calls);
            $cursor=$makeCursor();
            $cursor->rewind();
            same($before+1,$probe->calls);
            same(true,is_resource($probe->resource));
            same(0,$cursor->key());
            unset($cursor);
            same(false,is_resource($probe->resource));
            same(0,NativeStream::$openCount);
        }
        // Admission failures are still lazy and close the opened native
        // descriptor before reaching the caller.
        $probe->mode='unreadable';
        foreach ([static fn()=>$file->readChunks(1,2),static fn()=>$file->readLines(2,2)] as $makeCursor) {
            $before=$probe->calls;
            $cursor=$makeCursor();
            same($before,$probe->calls);
            $error=fails(ReadException::class,static fn()=>$cursor->rewind());
            same('Expected a seekable read-only stream at byte zero.',$error->getMessage());
            same($before+1,$probe->calls);
            same(false,is_resource($probe->resource));
            unset($cursor);
        }
        $probe->mode='ok';
        same(['x',"\n"],iterator_to_array($file->readChunks(1,2),false));
        same(["x\n"],iterator_to_array($file->readLines(2,2),false));
        same('', $file->readRange(0,0));
        same('', $fs->file('empty')->read(0));
        same([],iterator_to_array($fs->file('empty')->readChunks(1,0),false));
        same([],iterator_to_array($fs->file('empty')->readLines(1,0),false));
        same(0,NativeStream::$openCount);
        same("x\n",$file->read());
    }
    printf("PASS independent stream admission contracts: %d checks (%d stream factory variants)\n",$checks,count($factories));
}finally{removeTree($root);}
