<?php

declare(strict_types=1);

namespace Componenta\Clock {
    function hrtime(bool $asNumber=false): array|int|float|false
    {
        if($asNumber&&array_key_exists('admissionTime',$GLOBALS))return $GLOBALS['admissionTime'];
        return \hrtime($asNumber);
    }

    function time_nanosleep(int $seconds, int $nanoseconds): array|bool
    {
        $microseconds = $seconds * 1_000_000 + intdiv($nanoseconds, 1_000);
        if(isset($GLOBALS['admissionTime'])){
            $GLOBALS['admissionSleeps'][]=$microseconds;
            $GLOBALS['admissionTime']+=$microseconds*1000;
            return true;
        }
        return \time_nanosleep($seconds, $nanoseconds);
    }
}

namespace Componenta\Filesystem\Local {
    // All successful syscalls operate on a real private Linux fixture. Only the
    // selected stat observation or clock is replaced, independently of others.
    function admissionStat(string $kind,string $path,array|false $actual): array|false
    {
        $fault=&$GLOBALS['admissionFault'];
        if($fault===null||$fault['kind']!==$kind||$fault['path']!==$path)return $actual;
        ++$fault['calls'];
        if($fault['nth']!==null&&$fault['nth']!==$fault['calls'])return $actual;
        if($actual===false)throw new \RuntimeException('Expected an existing native fixture.');
        ++$fault['applied'];
        return ($fault['change'])($actual);
    }

    function lstat(string $filename): array|false
    {
        return admissionStat('lstat',$filename,\lstat($filename));
    }

    function fstat($handle): array|false
    {
        return admissionStat('fstat',stream_get_meta_data($handle)['uri'],\fstat($handle));
    }

    function fopen(string $filename,string $mode,bool $use_include_path=false,$context=null)
    {
        $handle=$context===null?\fopen($filename,$mode,$use_include_path):\fopen($filename,$mode,$use_include_path,$context);
        if(is_resource($handle)&&($GLOBALS['admissionTrack']??false))$GLOBALS['admissionHandles'][]=$handle;
        return $handle;
    }

    function touch(string $filename,?int $mtime=null,?int $atime=null): bool
    {
        ++$GLOBALS['admissionTouches'];
        return \touch($filename,$mtime,$atime);
    }

    function flock($handle,int $operation,&$wouldBlock=null): bool
    {
        if(($GLOBALS['admissionExpire']??false)&&stream_get_meta_data($handle)['uri']===$GLOBALS['admissionRoot']){
            $GLOBALS['admissionTime']=1_000_000;$wouldBlock=1;
            return false;
        }
        return \flock($handle,$operation,$wouldBlock);
    }

    function function_exists(string $function): bool
    {
        if($function==='fsync'&&($GLOBALS['admissionNoSync']??false))return false;
        return \function_exists($function);
    }
}

namespace {
    use Componenta\Filesystem\{StoragePath,DirectoryTransfer};
    use Componenta\Filesystem\Exception\{InvalidPathException,InvalidOperationException,EntryAlreadyExistsException,ReadException,WriteException};
    use Componenta\Filesystem\Local\{LocalFilesystem,WritableLocalFilesystem,LocalNamespace,LocalFileLocks,LocalStaging,FileMutationLockMode,FilePublicationMode};
    use Componenta\Filesystem\Local\Exception\{MutationBusyException,UnsafeEntryException,TimestampUpdateException};
    use Componenta\Filesystem\Memory\MemoryFilesystem;

    require __DIR__.'/bootstrap.php';
    $admissionFault=null;$admissionTrack=false;$admissionHandles=[];$admissionTouches=0;
    $base=sys_get_temp_dir().'/componenta-native-admission-'.bin2hex(random_bytes(12));
    mkdir($base,0700);

    // Check exception class explicitly. A warning, TypeError or unrelated
    // failure is not an acceptable substitute for a domain rejection.
    function rejects(string $type,callable $call): Throwable
    {
        try{$call();}catch(Throwable $error){
            same(true,$error instanceof $type,'Expected '.$type.', got '.$error::class.': '.$error->getMessage());
            return $error;
        }
        throw new RuntimeException('Expected '.$type);
    }

    function statFault(string $kind,string $path,callable $change,callable $operation,string $type,?int $nth=null): Throwable
    {
        $GLOBALS['admissionFault']=['kind'=>$kind,'path'=>$path,'change'=>$change,'nth'=>$nth,'calls'=>0,'applied'=>0];
        $GLOBALS['admissionTrack']=true;$GLOBALS['admissionHandles']=[];
        try{
            $error=rejects($type,$operation);
            same(true,$GLOBALS['admissionFault']['applied']>0,'Selected stat fault must actually execute.');
            foreach($GLOBALS['admissionHandles'] as $handle)same(false,is_resource($handle),'Native descriptor leaked after admission failure.');
            return $error;
        }finally{
            foreach($GLOBALS['admissionHandles'] as $handle)if(is_resource($handle))fclose($handle);
            $GLOBALS['admissionHandles']=[];$GLOBALS['admissionTrack']=false;$GLOBALS['admissionFault']=null;
        }
    }

    function changedField(string $field,int $value): Closure
    {
        return static function(array $stat)use($field,$value):array{$stat[$field]=$value;return $stat;};
    }

    function incrementedField(string $field): Closure
    {
        return static function(array $stat)use($field):array{++$stat[$field];return $stat;};
    }

    function logicalLength(int $length): StoragePath
    {
        return new StoragePath(str_repeat('a/',intdiv($length-1,2)).str_repeat('a',$length%2===0?2:1));
    }

    try{
        foreach($factories as $factory){
            $root=$base.'/root';mkdir($root,0700);$admissionRoot=$root;
            mkdir($root.'/d',0700);file_put_contents($root.'/f','original');file_put_contents($root.'/d/f','nested');
            $native=$root.'/f';
            foreach(['relative',$root."\0tail",'/', $base.'/absent',$native] as $invalid){
                rejects(InvalidPathException::class,static fn()=>new LocalFilesystem($invalid,$factory));
            }
            $fs=new LocalFilesystem($root,$factory);$ns=new LocalNamespace($root);
            // An uninitialized pool is definitively absent. Test the returned
            // value before indexing it, so a mutant cannot fail by warning.
            $device=\lstat($root)['dev'];
            foreach ([false,true] as $hierarchical) {
                try {
                    $absent=LocalFileLocks::inspect($ns,$root,$device,$hierarchical);
                } catch (Throwable $failure) {
                    throw new RuntimeException('An absent lock pool must not cause an inspection error.',previous:$failure);
                }
                same(null,$absent);
            }
            // The negative lookup optimization must not map failed stat of an
            // existing name to absence, even when the parent is enumerable.
            $missingProbe = $root.'/negative-lookup-probe';
            file_put_contents($missingProbe, 'data');
            try {
                statFault('lstat',$missingProbe,static fn(array $s):bool=>false,static fn()=>$fs->file('negative-lookup-probe')->exists(),ReadException::class);
            } finally { unlink($missingProbe); }
            same(false,$fs->file('negative-lookup-probe')->exists());
            // Model a cooperating writer publishing after the first negative
            // observation. The retry must not bypass admission checks.
            $retryProbe=$root.'/lookup-retry-probe';
            file_put_contents($retryProbe,'published');
            try {
                $admissionFault=['kind'=>'lstat','path'=>$retryProbe,'change'=>static fn(array $s):bool=>false,'nth'=>1,'calls'=>0,'applied'=>0];
                try {
                    same(true,$fs->file('lookup-retry-probe')->exists());
                    same(2,$admissionFault['calls']);
                    same(1,$admissionFault['applied']);
                } finally { $admissionFault=null; }

                // Persistent stat failure is still an error, not absence.
                statFault('lstat',$retryProbe,static fn(array $s):bool=>false,static fn()=>$fs->file('lookup-retry-probe')->exists(),ReadException::class);

                // Each second observation is validated, including native
                // identity constraints that cannot be inferred from readdir.
                foreach ([changedField('mode',0120777),incrementedField('dev'),changedField('nlink',2)] as $unsafe) {
                    $seen=0;
                    statFault('lstat',$retryProbe,static function(array $s)use(&$seen,$unsafe):array|false{
                        return ++$seen===1?false:$unsafe($s);
                    },static fn()=>$fs->file('lookup-retry-probe')->exists(),UnsafeEntryException::class);
                    same(2,$seen);
                }
                same('published',$fs->file('lookup-retry-probe')->read());
            } finally { unlink($retryProbe); }
            same(null,$fs->root->parent);same('',$fs->directory('d')->parent->path->value);
            same('d',$fs->file('d/f')->parent->path->value);
            same($root.'/'.str_repeat('x',255),$ns->nativePath(new StoragePath(str_repeat('x',255))));
            rejects(InvalidPathException::class,static fn()=>$ns->nativePath(new StoragePath(str_repeat('x',256))));
            $length=4095-strlen($root)-1;
            same(4095,strlen($ns->nativePath(logicalLength($length))));
            rejects(InvalidPathException::class,static fn()=>$ns->nativePath(logicalLength($length+1)));
            // Full logical address admission must still precede native
            // traversal, even when its first component is absent or a file.
            foreach (['missing','f','d'] as $prefix) {
                foreach ([str_repeat('x',256),LocalNamespace::STAGING_PREFIX.'private'] as $invalidSuffix) {
                    $invalidPath=new StoragePath($prefix.'/'.$invalidSuffix);
                    rejects(InvalidPathException::class,static fn()=>$ns->nativePath($invalidPath));
                    rejects(InvalidPathException::class,static fn()=>$ns->lookup($invalidPath));
                }
            }
            rejects(InvalidPathException::class,static fn()=>$ns->lookup(logicalLength($length+1)));
            // Root identity checks still precede invalid descendant admission.
            statFault('lstat',$root,incrementedField('ino'),static fn()=>$ns->lookup(new StoragePath('missing/'.str_repeat('x',256))),UnsafeEntryException::class);
            same(false,$fs->file('missing/valid')->exists());
            $stagingParentLength=4095-1-strlen(LocalStaging::PREFIX)-32-1-strlen(LocalStaging::MARKER);
            $longParent='/'.logicalLength($stagingParentLength-1)->value;
            same(4095,strlen(LocalStaging::pathFor($longParent.'/x').'/'.LocalStaging::MARKER));
            rejects(InvalidPathException::class,static fn()=>LocalStaging::pathFor($longParent.'a/x'));

            statFault('lstat',$root,static fn(array $s):bool=>false,static fn()=>new LocalNamespace($root),InvalidPathException::class);
            statFault('lstat',$root,changedField('mode',0100600),static fn()=>$fs->root->exists(),UnsafeEntryException::class);
            statFault('lstat',$root,incrementedField('dev'),static fn()=>$fs->root->exists(),UnsafeEntryException::class);
            statFault('lstat',$root,incrementedField('ino'),static fn()=>$fs->root->exists(),UnsafeEntryException::class);
            statFault('lstat',$root,static fn(array $s):bool=>false,static fn()=>$fs->root->exists(),UnsafeEntryException::class);
            statFault('lstat',$native,incrementedField('dev'),static fn()=>$fs->file('f')->metadata(),UnsafeEntryException::class);

            // Read/append descriptor validation: each condition fails alone.
            foreach(['open','openAppend'] as $method){
                $op=static fn()=>$ns->{$method}(new StoragePath('f'));
                foreach([static fn(array $s):bool=>false,changedField('mode',0040700),changedField('nlink',2)] as $change){
                    statFault('fstat',$native,$change,$op,UnsafeEntryException::class);
                }
                statFault('lstat',$native,incrementedField('ino'),$op,UnsafeEntryException::class,1);
                statFault('lstat',$native,incrementedField('ino'),$op,UnsafeEntryException::class,2);
            }
            same('original',file_get_contents($native));

            // Validate public and internal lock budgets at exact boundaries.
            $max=intdiv(PHP_INT_MAX,1000000);
            $maxFs=new WritableLocalFilesystem($root,$factory,lockWaitMilliseconds:$max);
            same($max,$maxFs->lockWaitMilliseconds);
            foreach(['lock','lockTopologyShared'] as $method){
                $call=static fn(int $wait)=>$method==='lock'?$ns->lock($wait):$ns->lockTopologyShared($wait,FileMutationLockMode::PerDirectory);
                rejects(InvalidArgumentException::class,static fn()=>$call(-1));
                rejects(InvalidArgumentException::class,static fn()=>$call($max+1));
                LocalNamespace::releaseLocks($call($max),true,null);
                $admissionTime=false;
                try{
                    LocalNamespace::releaseLocks($call(0),true,null);
                    rejects(WriteException::class,static fn()=>$call(1));
                }finally{unset($admissionTime);}
            }
            $admissionTime=0;$admissionSleeps=[];$admissionExpire=true;
            try{
                rejects(MutationBusyException::class,static fn()=>$ns->lock(1));
                same([],$admissionSleeps,'An expired budget must not perform another sleep.');
            }finally{unset($admissionTime,$admissionExpire);}
            $admissionNoSync=true;
            try{
                new WritableLocalFilesystem($root,$factory);
                rejects(InvalidArgumentException::class,static fn()=>new WritableLocalFilesystem($root,$factory,publicationMode:FilePublicationMode::Synced));
            }finally{unset($admissionNoSync);}

            // Native lock identity checks before and after the real flock.
            $lock=static fn()=>$ns->lock();
            statFault('fstat',$root,static fn(array $s):bool=>false,$lock,UnsafeEntryException::class);
            statFault('fstat',$root,incrementedField('ino'),$lock,UnsafeEntryException::class);
            statFault('fstat',$root,changedField('mode',0100600),$lock,UnsafeEntryException::class);
            statFault('lstat',$root,incrementedField('ino'),$lock,UnsafeEntryException::class,2);
            LocalNamespace::releaseLocks($ns->lock(),true,null);

            // Direct pool inspection isolates its pre-open checks from the
            // descriptor checks. Device and owner mismatches are synthesized.
            $striped=new WritableLocalFilesystem($root,$factory,fileMutationLockMode:FileMutationLockMode::Striped);
            $poolPath=$root.'/'.LocalFileLocks::NAME;
            $device=stat($root)['dev'];
            $inspect=static fn()=>LocalFileLocks::inspect($ns,$root,$device);
            $pool=$inspect();
            same(true,is_array($pool),'A published lock pool must not be reported absent.');
            same($poolPath,$pool[0]);
            rejects(UnsafeEntryException::class,static fn()=>LocalFileLocks::inspect($ns,$root,$device+1));
            statFault('lstat',$poolPath,changedField('mode',0040755),$inspect,UnsafeEntryException::class);
            statFault('lstat',$poolPath,static fn(array $s):bool=>false,$inspect,UnsafeEntryException::class);

            // Model a complete pool appearing between a negative lstat and
            // enumeration. A transient miss must be rechecked, not confused
            // with a persistently unreadable or malformed pool.
            $admissionFault=['kind'=>'lstat','path'=>$poolPath,'change'=>static fn(array $s):bool=>false,'nth'=>1,'calls'=>0,'applied'=>0];
            try {
                $observed=$inspect();
                same(true,is_array($observed),'The recovered stat must not be treated as absence.');
                same($poolPath,$observed[0]);
                same(1,$admissionFault['applied']);
                same(2,$admissionFault['calls']);
            } finally { $admissionFault=null; }
            // A retry is not permission to skip validation of the new observation.
            $admissionFault=[
                'kind'=>'lstat','path'=>$poolPath,'nth'=>null,'calls'=>0,'applied'=>0,
                'change'=>static function(array $s): array|false {
                    if($GLOBALS['admissionFault']['calls']===1)return false;
                    $s['mode']=0040755;
                    return $s;
                },
            ];
            try {
                rejects(UnsafeEntryException::class,$inspect);
                same(2,$admissionFault['calls']);
            } finally { $admissionFault=null; }

            $slot=LocalFileLocks::stripe(new StoragePath('d/f'));
            $slotPath=$poolPath.'/'.$slot;
            $entry=static fn()=>LocalFileLocks::entry($pool,$slot);
            foreach([static fn(array $s):bool=>false,incrementedField('dev'),incrementedField('uid'),changedField('mode',0100644),changedField('nlink',2),changedField('size',1)] as $change){
                statFault('lstat',$slotPath,$change,$entry,UnsafeEntryException::class);
            }
            $stripeLock=static fn()=>$ns->lock(0,[new StoragePath('d/f')],FileMutationLockMode::Striped);
            foreach([changedField('mode',0100644),changedField('nlink',2),changedField('size',1),incrementedField('uid')] as $change){
                statFault('fstat',$slotPath,$change,$stripeLock,UnsafeEntryException::class);
                statFault('lstat',$slotPath,$change,$stripeLock,UnsafeEntryException::class,2);
            }
            statFault('lstat',$slotPath,static fn(array $s):bool=>false,$stripeLock,UnsafeEntryException::class,2);
            LocalNamespace::releaseLocks($stripeLock(),true,null);
            same('nested',$striped->file('d/f')->read());

            // Recovery validates the marker's kind independently of its
            // length/content, and rejects wrong-device/wrong-owner payloads.
            $staging=LocalStaging::pathFor($native);LocalStaging::create($staging);
            $name=basename($staging);$marker=$staging.'/'.LocalStaging::MARKER;
            $payload=$staging.'/'.LocalStaging::PAYLOAD;
            file_put_contents($payload,'recoverable');chmod($payload,0600);
            $recover=static fn()=>$striped->recoverStaging('',$name,1);
            statFault('lstat',$marker,changedField('mode',0040700),$recover,UnsafeEntryException::class);
            statFault('lstat',$payload,incrementedField('dev'),$recover,UnsafeEntryException::class);
            statFault('lstat',$payload,incrementedField('uid'),$recover,UnsafeEntryException::class);
            same('recoverable',file_get_contents($payload));same(true,is_file($marker));
            same(true,$recover());same(false,is_dir($staging));

            // Synced timestamp changes must not reach touch on a failed
            // descriptor check, and may not alter a different native entry.
            $synced=new WritableLocalFilesystem($root,$factory,publicationMode:FilePublicationMode::Synced);
            $time=new DateTimeImmutable('@1700000000');
            $update=static fn()=>$synced->file('f')->setTimestamps($time,$time);
            $admissionTouches=0;
            foreach([static fn(array $s):bool=>false,changedField('nlink',2),incrementedField('dev'),incrementedField('ino'),changedField('mode',0040700)] as $change){
                statFault('fstat',$native,$change,$update,UnsafeEntryException::class);
            }
            statFault('lstat',$native,incrementedField('ino'),$update,UnsafeEntryException::class,2);
            same(0,$admissionTouches);
            $update();same(1,$admissionTouches);
            same(1700000000,$synced->file('f')->metadata()->modifiedAt->getTimestamp());
            same('original',file_get_contents($native));

            // The configured tree budget also caps portable imports.
            $memory=new MemoryFilesystem($factory);$memory->directory('source')->create();
            $memory->file('source/f')->write('payload');
            $limited=new WritableLocalFilesystem($root,$factory,maxTreeEntries:1);
            rejects(\Componenta\Filesystem\Exception\TraversalLimitExceededException::class,static fn()=>DirectoryTransfer::copy($memory->directory('source'),$limited->directory('imported'),100));
            same(false,$limited->directory('imported')->exists());
            same([],iterator_to_array($limited->stagingNames(),false));
            removeTree($root);
        }
        printf("PASS independent native admission contracts: %d checks (%d stream factory variants)\n",$checks,count($factories));
    }finally{
        $admissionFault=null;unset($admissionTime,$admissionExpire,$admissionNoSync);
        removeTree($base);
    }
}
