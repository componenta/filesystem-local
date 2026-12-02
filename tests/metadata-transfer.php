<?php

declare(strict_types=1);

use Componenta\Filesystem\{ConditionalStreamWritableFileInterface, FileTransfer, WriteMode};
use Componenta\Filesystem\Exception\{EntryAlreadyExistsException, EntryNotFoundException, EntryTypeMismatchException, SizeLimitExceededException, TransferSourceDeletionException};
use Componenta\Filesystem\Local\{LocalFilesystem, WritableLocalFilesystem};
use Componenta\Filesystem\Local\Exception\UnsafeEntryException;
use Componenta\Filesystem\Memory\MemoryFilesystem;

require __DIR__.'/bootstrap.php';
$base=sys_get_temp_dir().'/componenta-transfer-'.bin2hex(random_bytes(12));mkdir($base,0700);
try {
    foreach($factories as $factory){
        mkdir($base.'/a',0700);mkdir($base.'/b',0700);
        $a=new WritableLocalFilesystem($base.'/a',$factory);$b=new WritableLocalFilesystem($base.'/b',$factory);$ro=new LocalFilesystem($base.'/a',$factory);
        $source=$a->file('f');$target=$b->file('f');$source->write("a\0\xffb");
        touch($base.'/a/f',1700000000,1600000000);
        $metadata=$source->metadata();same(4,$metadata->size);same(null,$metadata->createdAt);same(1700000000,$metadata->modifiedAt->getTimestamp());same(1600000000,$metadata->accessedAt->getTimestamp());same('UTC',$metadata->modifiedAt->getTimezone()->getName());same('UTC',$metadata->accessedAt->getTimezone()->getName());
        same(true,$source instanceof ConditionalStreamWritableFileInterface);same(false,$ro->file('f') instanceof ConditionalStreamWritableFileInterface);
        FileTransfer::copy($ro->file('f'),$target,4);same("a\0\xffb",$target->read());same("a\0\xffb",$source->read());
        $target->write('existing');fails(EntryAlreadyExistsException::class,static fn()=>FileTransfer::move($source,$target));same('existing',$target->read());same("a\0\xffb",$source->read());
        FileTransfer::copy($source,$target,mode:WriteMode::Replace);same("a\0\xffb",$target->read());
        // Same-store alias is not mistaken for a different file during a create-only move.
        fails(EntryAlreadyExistsException::class,static fn()=>FileTransfer::move($source,$a->file('f')));same("a\0\xffb",$source->read());
        $target->delete();fails(SizeLimitExceededException::class,static fn()=>FileTransfer::move($source,$target,3));same(false,$target->exists());same(true,$source->exists());
        FileTransfer::move($source,$target,4);same(false,$source->exists());same("a\0\xffb",$target->read());
        fails(EntryNotFoundException::class,static fn()=>$source->metadata());
        $b->directory('dir')->create();fails(EntryTypeMismatchException::class,static fn()=>$b->file('dir')->metadata());
        symlink($base.'/b/f',$base.'/a/link');fails(UnsafeEntryException::class,static fn()=>$a->file('link')->metadata());unlink($base.'/a/link');
        $input=$factory->createStream('prefix-data');$input->seek(7);$source->writeStreamWithMode($input,WriteMode::Create,4);same('data',$source->read());same(11,$input->tell());same(true,$input->isReadable());$input->close();
        $input=$factory->createStream('conflict');try{fails(EntryAlreadyExistsException::class,static fn()=>$source->writeStreamWithMode($input,WriteMode::Create));same(0,$input->tell());same('data',$source->read());}finally{$input->close();}
        if(function_exists('posix_geteuid')&&posix_geteuid()!==0){
            // Source deletion denied after successful destination copy: do not roll back destination.
            chmod($base.'/a',0500);$target->delete();
            try{fails(TransferSourceDeletionException::class,static fn()=>FileTransfer::move($source,$target));same('data',$source->read());same('data',$target->read());}finally{chmod($base.'/a',0700);}
        }
        // CI installs the real memory adapter as an explicit dev fixture. Offline use is supported too.
        if(!class_exists(MemoryFilesystem::class))throw new RuntimeException('Cross-adapter test requires MemoryFilesystem.');
        $memory=new MemoryFilesystem($factory);$memoryFile=$memory->file('f');
        FileTransfer::copy($source,$memoryFile);same('data',$memoryFile->read());same('data',$source->read());
        $target->delete();FileTransfer::move($memoryFile,$target);same(false,$memoryFile->exists());same('data',$target->read());
        $memoryFile->write(str_repeat("\x00\xff",65536));$target->delete();
        FileTransfer::copy($memoryFile,$target,131072);same(hash('sha256',$memoryFile->read()),hash('sha256',$target->read()));
        $target->write('');$memoryFile->delete();FileTransfer::move($target,$memoryFile,0);same('', $memoryFile->read());same(false,$target->exists());
        removeTree($base.'/a');removeTree($base.'/b');
    }
    printf("PASS cross-storage transfers and local metadata: %d checks (%d stream factory variants)\n",$checks,count($factories));
} finally { removeTree($base); }
