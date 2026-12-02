<?php

declare(strict_types=1);

namespace Componenta\Filesystem\Local {
    function fstat($handle): array|false
    {
        if (($GLOBALS['readStatFail'] ?? false) && stream_get_meta_data($handle)['uri'] === $GLOBALS['readProbePath']) {
            $GLOBALS['readProbeHandle'] = $handle;
            return false;
        }
        return \fstat($handle);
    }

    function fclose($handle): bool
    {
        if (stream_get_meta_data($handle)['uri'] !== $GLOBALS['readProbePath']) return \fclose($handle);
        ++$GLOBALS['readCloseCalls'];
        $ok = \fclose($handle);
        if ($GLOBALS['readCloseMode'] === 'throw') throw new \RuntimeException('native close failure');
        return $GLOBALS['readCloseMode'] === 'false' ? false : $ok;
    }
}

namespace {
    use Componenta\Filesystem\Exception\ReadException;
    use Componenta\Filesystem\Local\Exception\{ReadCleanupException, UnsafeEntryException};
    use Componenta\Filesystem\Local\LocalFilesystem;
    use Componenta\Filesystem\Local\Tests\NativeStream;
    use Psr\Http\Message\{StreamFactoryInterface, StreamInterface};

    require __DIR__.'/bootstrap.php';
    $root = sys_get_temp_dir().'/componenta-read-cleanup-'.bin2hex(random_bytes(12));
    mkdir($root,0700);
    $readProbePath=$root.'/f';
    file_put_contents($readProbePath,'data');
    $readStatFail=false;$readCloseMode='normal';$readCloseCalls=0;$readProbeHandle=null;
    try {
        foreach ($factories as $factory) {
            $faulty = new class($factory) implements StreamFactoryInterface {
                public string $mode='factory';
                public mixed $resource=null;
                public function __construct(private StreamFactoryInterface $delegate) {}
                public function createStream(string $content=''): StreamInterface { return $this->delegate->createStream($content); }
                public function createStreamFromFile(string $filename,string $mode='r'): StreamInterface { return $this->delegate->createStreamFromFile($filename,$mode); }
                public function createStreamFromResource($resource): StreamInterface {
                    $this->resource=$resource;
                    if ($this->mode==='factory') throw new RuntimeException('factory failure');
                    return new class($resource,$this->mode) extends NativeStream {
                        private bool $failClose;
                        public function __construct($resource,private readonly string $mode) {
                            parent::__construct($resource);
                            $this->failClose=in_array($mode,['wrapper','owned-close','owned-read-close'],true);
                        }
                        public function isReadable(): bool { return str_starts_with($this->mode,'owned-') && parent::isReadable(); }
                        public function read(int $length): string {
                            if ($this->mode==='owned-read-close') throw new RuntimeException('injected read failure');
                            return parent::read($length);
                        }
                        public function close(): void {
                            if ($this->failClose) { $this->failClose=false; throw new RuntimeException('wrapper close failure'); }
                            parent::close();
                        }
                    };
                }
            };
            $fs=new LocalFilesystem($root,$faulty);$file=$fs->file('f');
            // Native verification failure plus native close failure.
            $readStatFail=true;
            foreach (['false','throw'] as $mode) {
                $readCloseMode=$mode;$readCloseCalls=0;
                $error=fails(ReadCleanupException::class,static fn()=>$file->readStream());
                same(true,$error->readFailure instanceof UnsafeEntryException);
                same(1,$readCloseCalls);same(false,is_resource($readProbeHandle));
            }
            $readStatFail=false;
            // A factory exception and a false-returning native close both survive.
            foreach (['false','throw'] as $mode) {
                $readCloseMode=$mode;$readCloseCalls=0;$faulty->mode='factory';
                $error=fails(ReadCleanupException::class,static fn()=>$file->readStream());
                same('factory failure',$error->readFailure->getMessage());
                same(1,$readCloseCalls);same(false,is_resource($faulty->resource));
            }
            // Both the wrapper and its native fallback fail; retain all three causes.
            $readCloseMode='throw';$readCloseCalls=0;$faulty->mode='wrapper';
            $error=fails(ReadCleanupException::class,static fn()=>$file->readStream());
            same(true,$error->readFailure instanceof ReadException);
            same('wrapper close failure',$error->getPrevious()->getMessage());
            same('native close failure',$error->nativeCloseFailure->getMessage());
            same(true,$error instanceof \Componenta\Filesystem\Exception\ReadCleanupException);
            same(1,$readCloseCalls);same(false,is_resource($faulty->resource));
            $readCloseMode='normal';$readCloseCalls=0;
            $error=fails(ReadCleanupException::class,static fn()=>$file->readStream());
            same('wrapper close failure',$error->getPrevious()->getMessage());
            same(null,$error->nativeCloseFailure);same(1,$readCloseCalls);same(false,is_resource($faulty->resource));
            // Successful wrapper cleanup must not close the native handle twice.
            $faulty->mode='invalid';$readCloseCalls=0;
            fails(ReadException::class,static fn()=>$file->readStream());
            same(0,$readCloseCalls);same(false,is_resource($faulty->resource));
            // Once admitted, the adapter still owns the original descriptor
            // for read(), readRange() and iterators. A failing wrapper must
            // not prevent the native fallback or hide a primary read failure.
            foreach ([
                static fn()=>$file->read(),
                static fn()=>$file->readRange(0,2),
                static fn()=>iterator_to_array($file->readChunks(2,null),false),
                static fn()=>iterator_to_array($file->readLines(10,null),false),
            ] as $operation) {
                foreach (['normal','false','throw'] as $mode) {
                    $readCloseMode=$mode;$readCloseCalls=0;$faulty->mode='owned-close';
                    $error=fails(ReadCleanupException::class,$operation);
                    same(null,$error->readFailure);
                    same('wrapper close failure',$error->getPrevious()->getMessage());
                    same($mode!=='normal',$error->nativeCloseFailure!==null);
                    same(1,$readCloseCalls);same(false,is_resource($faulty->resource));

                    $readCloseCalls=0;$faulty->mode='owned-read-close';
                    $error=fails(ReadCleanupException::class,$operation);
                    same(true,$error->readFailure instanceof ReadException);
                    same('wrapper close failure',$error->getPrevious()->getMessage());
                    same($mode!=='normal',$error->nativeCloseFailure!==null);
                    same(1,$readCloseCalls);same(false,is_resource($faulty->resource));
                }
            }
            $readCloseMode='normal';
            same('data',(new LocalFilesystem($root,$factory))->file('f')->read());
        }
        printf("PASS read cleanup fault contract: %d checks (%d stream factory variants)\n",$checks,count($factories));
    } finally { removeTree($root); }
}
