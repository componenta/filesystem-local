<?php

declare(strict_types=1);

return [
    ['create-overwrites','src/LocalMutation.php','if ($entry !== null && $mode === WriteMode::Create)','if (false)','tests/write.php'],
    ['replace-creates','src/LocalMutation.php','if ($entry === null && $mode === WriteMode::Replace)','if (false)','tests/write.php'],
    ['hardlink-admission','src/LocalNamespace.php',"if (\$kind === self::FILE && \$stat['nlink'] !== 1)","if (false)",'tests/run.php'],
    ['hierarchical-leaf-lock','src/LocalFileLocks.php','$mode = $i === $last ? LOCK_EX : LOCK_SH;','$mode = LOCK_SH;','tests/hierarchy-contract.php'],
    ['hierarchical-ancestor-lock','src/LocalFileLocks.php','$mode = $i === $last ? LOCK_EX : LOCK_SH;','$mode = LOCK_EX;','tests/hierarchy-contract.php'],
    ['staging-file-sync','src/LocalStagedFile.php','if ($this->publicationMode === FilePublicationMode::Synced) LocalSync::resource($handle, false);','/* file sync skipped */','tests/durability.php'],
    ['tree-entry-budget','src/LocalTreeMutation.php','count($plan) >= $this->maxTreeEntries','count($plan) > $this->maxTreeEntries','tests/tree-budget.php'],
    ['tree-aggregate-bytes','src/LocalTreeMutation.php',"\$remaining -= \$stat['size'];",'/* aggregate size not charged */','tests/tree-transfer.php'],
    ['recovery-marker-validation','src/LocalStagingRecovery.php',"|| @file_get_contents(\$marker, false, null, 0, strlen(\$signature) + 1) !== \$signature","/* ignore marker contents */",'tests/recovery.php'],
    ['timestamp-readback','src/LocalTimestampMutation.php',"if (\$after['mtime'] !== \$mtime || \$after['atime'] !== \$atime)","if (false)",'tests/timestamps.php'],
    ['read-cleanup-native-false','src/LocalNamespace.php',"if (!@fclose(\$handle)) throw new ReadException('Cannot close native read descriptor.');","@fclose(\$handle);",'tests/read-cleanup.php'],
    ['staging-marker-short-write','src/LocalStaging.php','@fwrite($handle, $bytes) !== strlen($bytes)','@fwrite($handle, $bytes) === false','tests/staging-failures.php'],
    ['staging-marker-flush','src/LocalStaging.php',' || !@fflush($handle)',' /* skip marker flush */','tests/staging-failures.php'],
    ['staging-cleanup-primary','src/LocalStaging.php','throw new MutationCleanupException(false, $failure, $cleanup);','throw $cleanup;','tests/staging-failures.php'],
    ['staging-finish-committed','src/LocalStaging.php','new MutationCleanupException($published, $failure, $cleanup)','new MutationCleanupException(false, $failure, $cleanup)','tests/staging-failures.php'],
    ['staging-at-path-limit','src/LocalTreeMutation.php','- $prefixLength > 4095','- $prefixLength >= 4095','tests/staging-boundaries.php'],
    ['staging-state-prepare','src/LocalStagedFile.php','$this->created || $this->finished','$this->created && $this->finished','tests/staging-boundaries.php'],
    ['staging-state-publish','src/LocalStagedFile.php','!$this->prepared || $this->finished','!$this->prepared && $this->finished','tests/staging-boundaries.php'],
    ['lock-pool-path-boundary','src/LocalFileLocks.php',"strlen(\$payload . '/protocol') > 4095","strlen(\$payload . '/protocol') >= 4095",'tests/staging-boundaries.php'],
    ['lock-pool-protocol-flush','src/LocalFileLocks.php','!== strlen($content) || !@fflush($handle)','!== strlen($content) && !@fflush($handle)','tests/staging-boundaries.php'],
    ['native-copy-reported-count','src/LocalTreeMutation.php',"\$copied === false || \$copied !== \$stat['size']","\$copied === false && \$copied !== \$stat['size']",'tests/staging-boundaries.php'],
    ['native-copy-eof','src/LocalTreeMutation.php',"@fread(\$input, 1) !== '' || !feof(\$input)","@fread(\$input, 1) !== '' && !feof(\$input)",'tests/staging-boundaries.php'],
    ['tree-root-destination','src/LocalTreeMutation.php','$source->isRoot || $destination->isRoot','$source->isRoot && $destination->isRoot','tests/staging-boundaries.php'],
    ['pool-transient-stat-retry','src/LocalFileLocks.php',"                \$stat = @lstat(\$directory);\n                if (\$stat === false) throw new UnsafeEntryException('Cannot inspect the file lock pool.');","                throw new UnsafeEntryException('Cannot inspect the file lock pool.');",'tests/native-admission.php'],
];
