# Componenta Filesystem Local

Development-stage Linux adapter (read-only and writable storage variants) for [Componenta Filesystem](https://github.com/componenta/filesystem). PHP 8.4+, PSR-17 stream factory, Componenta StreamReader and ResourceStreamWriter.

```php
use Componenta\Filesystem\Local\LocalFilesystem;
use Componenta\Filesystem\DirectoryTraversalMode;
use Componenta\Filesystem\FileReadMode;
use GuzzleHttp\Psr7\HttpFactory;

$storage = new LocalFilesystem('/srv/app/uploads', new HttpFactory());
$file = $storage->file('products/image.webp');
foreach ($file->getIterator()->withMode(FileReadMode::Chunks)->withChunkSize(65536) as $chunk) {
    // Process bounded chunks without buffering the whole file.
}
foreach ($storage->root->getIterator()->withMode(DirectoryTraversalMode::Recursive)->files() as $entry) {
    echo $entry->path->value;
}
```

Construction resolves an existing trusted absolute root to its canonical path, rejects the system root, and records the directory's device/inode identity. File and directory handles are immutable address references. They do not perform I/O at construction. Storage identity cannot be cloned or serialized; serializing an associated handle fails too. `readStream()` opens a fresh read-only file resource and transfers ownership to a trusted PSR-17 factory; its caller must close the returned stream. Other operations close the owned stream in `finally`. A suspended iterator can retain the open stream until exhausted or released. StreamReader provides the binary-safe reading algorithms; opening is performed on a verified resource rather than delegating to a second path-based open. File metadata contains the observed byte size, last modification and last access timestamps (UTC, native second resolution); Linux ctime is not creation time, so createdAt remains null.

## Security boundary

This adapter supports regular files and directories in a dedicated, application-controlled Linux directory. It rejects symlink components, files with multiple hard links, special files, unsupported logical names, native paths over 4095 bytes, native components over 255 bytes, and observed replacement of the root. When opening a file, pre-open and post-open path identity is compared with the opened descriptor. An unsuccessful `lstat` is not silently interpreted as absence: the verified parent's names must establish that the component is absent. If the parent cannot be enumerated or an existing entry cannot be inspected, a read exception is raised. A missing ancestor or a regular-file ancestor implies that its descendants are absent. An unsupported entry encountered in a directory listing fails the traversal, rather than being silently skipped.

**Not an adversarial filesystem sandbox.** Native PHP path APIs cannot provide atomic directory-relative no-follow resolution for an entire pathname. The checks do not eliminate TOCTOU races. Deploy only where untrusted users cannot replace root ancestors or mutate native directory entries concurrently, and where the root does not contain untrusted mounts, bind mounts or network filesystems. Permission and namespace isolation must be enforced by deployment. Do not mount arbitrary user-writable host directories and assume the adapter confines hostile access. Root aliases provided by trusted configuration are canonicalized at construction. The adapter does not protect against untrusted PHP code, malicious stream factories, reflection or arbitrary object deserialization. Windows and remote filesystems have not been supported or tested. Path-based locking requires bytewise case-sensitive native names with no case-folding or normalization aliases (including per-directory casefold settings); configure the filesystem accordingly. The PHP adapter cannot certify that property on arbitrary mounts.

Directory iteration performs identity and component checks per candidate; it is deliberately not a benchmark-optimized implementation. Relative path limits are logical limits in the core, not promises of valid native filenames on every backend. Directory contents and file bytes can change between traversals; no consistent snapshot is promised. Read limits are checked during consumption, so an iterator can yield valid bytes before reporting a limit violation.

## Development and verification

The production Composer manifest declares intended stable version ranges. Stable registry-only installation has not been verified. Reproduce the tested development environment using the exact checkout revisions and path-repository commands in [the CI workflow](.github/workflows/ci.yml). That workflow is the authoritative dependency-revision list:

- `componenta/filesystem`, `componenta/stream-reader` and `componenta/resource-stream-writer`: runtime dependencies.
- `componenta/filesystem-memory`: development-only dependency for cross-adapter contracts.

Use a disposable checkout, configure the four explicit path repositories as shown in CI, and change only that test root's requirements to the declared development versions (Memory remains a development requirement). Run `composer update --no-plugins --no-scripts`, `composer test` and `composer analyse`. Run the Linux tests unprivileged to exercise permission-specific failures. CI verifies the native-resource test stream factory and the installed Guzzle PSR-17 factory on PHP 8.4 and 8.5.

Offline test doubles are not evidence of registry installation or Guzzle compatibility. See [verification](docs/verification.md) for the recorded CI results and limitations.

## Writable storage

```php
use Componenta\Filesystem\Local\WritableLocalFilesystem;
use Componenta\Filesystem\WriteMode;
use GuzzleHttp\Psr7\HttpFactory;

$storage = new WritableLocalFilesystem('/srv/app/uploads', new HttpFactory());
$storage->directory('products/123')->create(recursive: true);
$file = $storage->file('products/123/data.txt');
$file->writeWithMode('content', WriteMode::Create);
$file->append("\nmore");
```

`LocalFilesystem` remains read-only. `WritableLocalFilesystem` adds upsert, conditional create/replace, stream writes, append, same-storage file copy/move and deletion, explicit directory creation, empty-directory deletion, recursive deletion, and same-storage directory copy/move. File handles remain immutable; copy and move return destination handles. Parent directories must exist unless explicitly created. Optional `publicationMode: FilePublicationMode::Synced` requests file and directory synchronization for staged publications and ordinary namespace mutations (create, move, delete); `lockWaitMilliseconds` enables bounded waiting for the mutation lock set (default 0, fail-fast). In the default mode, file mutations in different direct parent directories may run in parallel; directory mutations and direct children of the root use an exclusive root barrier. The default locking mode needs no persistent lock files. Neither option removes the trusted namespace or cooperating-writer requirements. See [mutation semantics](docs/mutations.md) before deploying writable storage. Directory copy publishes a complete staged tree atomically; recursive deletion can report partial progress. Native copy/move are same-storage; portable cross-storage transfers are available through the Core transfer helpers. Windows support and application integration are not implemented. No release has been published.

## Recovering interrupted staging operations

```php
$names = iterator_to_array($storage->stagingNames('products/123'), false);
// Inspect the names and explicitly select a candidate for recovery.
$storage->recoverStaging('products/123', $selectedName);
```

Discovery includes active and unverified names; do not treat it as permission to delete. Recovery coordinates through the exclusive topology barrier and rejects unsupported, legacy, malformed or unverified containers. See [the recovery contract](docs/mutations.md#explicit-staging-recovery). It does not certify durability after power loss.

## Appending large files

```php
use Componenta\Filesystem\Local\AppendMode;

$file->append($content); // Default: atomic replacement.
$file->append($content, AppendMode::InPlace); // Native append; no rewrite.
```

In-place append preserves the existing inode and permissions, avoids staging and does not require reading old content. It can expose a partial append on failure. Do not retry an `InPlaceAppendException` or a post-write synchronization/cleanup failure blindly. See [append semantics](docs/mutations.md#append-modes).

In `Synced` mode, `NamespaceSyncException` distinguishes an already completed namespace change from an interrupted multi-entry operation and reports the directory whose synchronization could not be confirmed, with the number of entries changed. See [namespace synchronization](docs/mutations.md#namespace-synchronization). This is not a guarantee of persistence through actual power loss.

## Large directory operations

```php
use Componenta\Filesystem\Local\{FilePublicationMode, TreeDeletionSyncMode, WritableLocalFilesystem};

$storage = new WritableLocalFilesystem(
    $root,
    $streamFactory,
    publicationMode: FilePublicationMode::Synced,
    maxTreeEntries: 100_000,
    treeDeletionSyncMode: TreeDeletionSyncMode::PerParent,
);
```

The optional tree-entry budget includes the source directory and descendants, and refuses oversized operations before mutation. The default is unlimited. `PerParent` is an opt-in synchronization policy for recursive deletion; it reduces sync calls but enlarges the crash window to a group of siblings. The default `PerEntry` policy remains unchanged. See [mutation semantics](docs/mutations.md). The tree-copy benchmark can be run with `php benchmarks/tree-copy.php 10000` after installing the development fixture.

## Concurrent file mutations within one directory

```php
use Componenta\Filesystem\Local\{FileMutationLockMode, WritableLocalFilesystem};

$storage = new WritableLocalFilesystem(
    $root,
    $streamFactory,
    lockWaitMilliseconds: 500,
    fileMutationLockMode: FileMutationLockMode::Striped,
);
```

`PerDirectory` remains the default. The opt-in `Striped` mode uses a fixed private pool of 256 stable lock files plus a protocol marker. It permits independent file mutations in one directory and safely coordinates with per-directory writers. Colliding paths serialize. Root-level and directory mutations still require exclusive root admission. Do not remove the reserved lock pool while writers can access the storage. The first striped constructor provisions it under the root lock; subsequent constructors reuse it. See [the locking protocol and deployment constraints](docs/mutations.md#striped-file-mutation-locks).

## Prepared streaming writes

```php
use Componenta\Filesystem\Local\StreamWriteMode;
use Componenta\Filesystem\WriteMode;

$file->writeStream(
    $input,
    maxBytes: 64 * 1024 * 1024,
    streamMode: StreamWriteMode::Prepared,
    writeMode: WriteMode::Create,
);
```

The default `Locked` mode acquires destination locks before consuming input. Optional `Prepared` mode stages input under the shared topology barrier and acquires destination locks only to check the condition and publish the completed file. It works with all supported coordination modes, uses one content copy and retains the same recovery protocol. Conditions are evaluated against the current destination at admission. A late `PreparedWriteBusyException` or conditional failure may leave input consumed but no publication from this write. In PerDirectory/Striped modes, root-level destinations fall back to `Locked`, and directory changes and recovery remain excluded during preparation. Hierarchical mode stages under the root instead; directory changes may proceed, and root-level Prepared is supported. See [the prepared-write contract](docs/mutations.md#prepared-stream-writes).

## Hierarchical mutation coordination (opt-in)

```php
use Componenta\Filesystem\Local\{FileMutationLockMode, WritableLocalFilesystem};

// First provision a NEW, empty, dedicated root while all writers are stopped.
$storage = new WritableLocalFilesystem(
    $root,
    $streamFactory,
    fileMutationLockMode: FileMutationLockMode::Hierarchical,
);
```

This mode protects each requested logical path exclusively and its proper ancestors with shared locks, using a distinct fixed pool of 256 stable stripes. Independent subtrees and direct root files may be mutated concurrently; conflicts and hash collisions serialize. Directory copy/move protect both source and destination; recursive mkdir conservatively protects its entire top-level branch. The root barrier still excludes maintenance recovery while any write is active. Prepared writes use the root staging area and evaluate the destination's current parent/path at publication; they require write access to the root. When used with Synced publication, both affected parent directories are synchronized if different.

**Protocol isolation is mandatory.** Hierarchical coordination is not compatible with legacy writers, including older package revisions. First provisioning refuses a nonempty root (including a preexisting legacy pool). Migrate data offline into a fresh root after stopping every old writer. All future writers must use the hierarchical mode and this protocol revision; do not remove or replace its pool while any writer can access it. The current revision rejects incompatible legacy constructors and checks for visible hierarchical infrastructure at mutation admission, but older versions cannot enforce that check, and live protocol switching is unsupported. Read-only storage does not participate in this protocol. See [hierarchical coordination](docs/mutations.md#hierarchical-mutation-coordination) for exact semantics and constraints.

## Cross-storage file transfers

`WritableLocalFile` implements the core `ConditionalStreamWritableFileInterface`; `writeStreamWithMode` uses the ordinary locked write protocol. Use `FileTransfer::copy($source, $destination)` to transfer contents without overwrite between Local, Memory, and other capable adapters. An explicit `Replace` or `Upsert` can be requested for copy. `FileTransfer::move` copies with Create and deletes only after copy and source-stream cleanup succeed. This is not a transaction; callers must provide exclusive control of both endpoints and choose sufficient destination durability. Use same-storage `moveTo` for native rename semantics. Cross-storage transfer does not preserve metadata.

The cross-adapter tests require the Memory development fixture pinned in [the CI workflow](.github/workflows/ci.yml). CI checks it out and installs it through an explicit path repository. Memory is not a runtime dependency of Local.

## Cross-storage directory trees

```php
use Componenta\Filesystem\DirectoryTransfer;

DirectoryTransfer::copy($sourceDirectory, $local->directory('products'), maxEntries: 10000, maxBytes: 512 * 1024 * 1024);
```

The writable Local directory implements `TreeImportableDirectoryInterface`. It validates the rebased tree and stages all directories and file bytes before atomic create-only publication. The per-call entry budget is capped by the storage's configured `maxTreeEntries`; the byte budget counts the actual cumulative file bytes. All three coordination modes are supported. Same or nested canonical Local storage roots are rejected for portable tree import; use native same-storage operations instead. See [the tree import contract](docs/mutations.md#portable-directory-tree-import).

Read-only and writable directory handles implement `DirectoryMetadataProviderInterface`. Directory timestamps use verified native mtime/atime in UTC at second resolution. Creation time remains unknown; directory stat size is not exposed as a portable content size.

## Temporary resources

```php
use Componenta\Filesystem\TemporaryResource;

$temporary = TemporaryResource::createDirectory($storage->directory('work'));
try {
    $temporary->entry->file('payload')->write('data');
} finally {
    $temporary->close();
}
```

The parent must already exist and be under exclusive application control. `createExclusive()` is supported in all three coordination modes. In Synced mode it synchronizes the created directory and its parent. Temporary resources use ordinary logical names (`tmp-` plus random hexadecimal bytes); they are not internal staging containers. They are visible in normal listings and never removed by staging recovery. `release()` leaves the resource in place; close failures are terminal for the lease. No destructor, TTL or background cleanup is provided. Keep control of the resource's path and ancestors until close/release.

## Explicit timestamp updates

Writable file and directory handles implement `TimestampWritableEntryInterface`. Use `setTimestamps($modifiedAt, $accessedAt)` to set both dates of an existing entry at native whole-second precision, including a directory root. Read-only handles do not expose this capability. The adapter verifies the observed values after native `touch`, so unsupported filesystem date ranges are not silently accepted. In Synced mode a verified read descriptor is acquired before mutation and synchronized afterwards. A `TimestampUpdateException` reports whether the requested seconds were observed before a later verification/synchronization failure. See [timestamp mutation semantics](docs/mutations.md#timestamp-mutation). Native timestamp policies and subsequent reads may change observations.

Create-only file writes reject a supported occupied target of either kind with `EntryAlreadyExistsException`. Wrong-kind parents and unsupported native entries are not target collisions; Replace/Upsert retain type-mismatch behavior.

`composer coverage` measures executable-line coverage with Xdebug and the pinned Core development fixture in `.ci/filesystem`. CI reports PHP 8.4 line coverage as a downloadable artifact, including per-file uncovered lines; ordinary tests and PHPStan continue on PHP 8.4/8.5. Normally terminating PHP script workers are included, but killed workers and `php -r` invocations cannot supply records through the prepend hook. This is not branch or mutation coverage.

`composer mutate:targeted` runs the selected behavioral mutation manifest using the pinned Core tool. It tests a private copy, verifies the baseline and syntax, and reports survived, invalid and inconclusive mutations separately. This is a targeted regression sensitivity check, not an exhaustive automatic mutation score.

`composer mutate:automatic` followed by `composer mutate:report` runs the shared Core automatic operator audit over all supported operator occurrences in this adapter's `src/`. Tests are not excluded based on coverage. The conservative kill ratio is restricted to the declared operator families and retains inconclusive outcomes; it is not a general MSI. The pinned development fixture includes the mutation tools. The ordinary CI gate still uses the targeted mutation manifest; the automatic audit is exercised on its dedicated audit branch.

## Comparative workloads

Run `XDEBUG_MODE=off php -d opcache.enable_cli=0 benchmarks/workloads.php 5` after installing the pinned development fixtures. The script compares process-local Memory with three Local lock protocols for repeated 4 KiB writes, Atomic and InPlace append on a 4 MiB file, and four independent workers writing 256 KiB streams under deliberately slow input. Pool creation, fixture setup, verification and cleanup are outside timed sections. One warmup per case is excluded; measured samples rotate case order and report median/min/max. Concurrent timing starts at the release barrier, not worker startup. All output is verified. Reports are informational, not absolute CI performance gates; they measure Atomic publication on the runner filesystem, not production throughput or power-loss durability. Memory and Local, and Atomic/InPlace append, have different guarantees.

Deep directory traversal retains at most 16 suspended native directory listings per storage namespace. Beyond that budget, it snapshots direct names and closes the native listing before yielding entries. This preserves depth-first order and per-entry admission. The optional final constructor parameter `maxBufferedDirectoryNames` (default 65,536, nonnegative) caps the total number of non-reserved native names retained in all active overflow snapshots within one storage instance. A snapshot that exceeds the budget raises `TraversalLimitExceededException` before yielding entries from that snapshot; failure and iterator disposal release reservations. Zero disables nonempty overflow snapshots but leaves shallow enumeration available. Logical result/scan limits are independent of this native buffer limit. This is a per-instance name-slot budget, not an exact byte quota or a process-wide descriptor or memory limit.

Negative native lookup remains a linear directory scan when `lstat()` cannot identify a target. The scan does not use a persistent name cache: another cooperating process can change the directory, and PHP's second-resolution stat fields are not a safe invalidation token. A dedicated non-yielding scan avoids per-name generator and error-handler overhead while retaining explicit read errors and the exact-name check. Mass creation in one large directory can still be quadratic; use bounded fan-out or an explicitly designed batch interface rather than weakening absence verification.

For adapter-owned complete, range, line and chunk reads, the original native descriptor remains available for a final cleanup attempt after the PSR-7 wrapper closes or throws. A failed wrapper close is still reported, including the primary read failure and any native fallback failure. A successful public `readStream()` instead transfers ownership to the caller; the adapter cannot supervise later closure of that stream.

For mass creation of small files in one existing directory, use the create-only batch:

```php
$storage->directory('products')->createFiles([
    ['one.txt', 'first'],
    ['two.txt', 'second'],
], maxEntries: 1000, maxBytes: 16 * 1024 * 1024);
```

This performs one absence scan under exclusive directory admission, then independently publishes each file. The batch is not an all-or-nothing transaction; see the [batch creation contract](docs/mutations.md#create-only-batches-of-direct-files).

### Optional tree content budget

Use `new WritableLocalFilesystem($root, $streamFactory, maxTreeBytes: 104857600)` to cap the total file contents copied by a native directory copy or portable directory import. The default `null` does not impose a byte ceiling; zero permits only trees with empty files. A caller-supplied import budget cannot override the configured ceiling. This option is separate from `maxTreeEntries` and does not limit ordinary file operations, native moves, deletion, or total storage usage. See [mutation semantics](docs/mutations.md).
