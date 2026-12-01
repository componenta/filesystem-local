# Executed verification — 2026-12-01

Linux, PHP 8.4.24 CLI. The offline fixture used checked PSR-7/PSR-17 interface declarations and the actual StreamReader source from commit `d9b97e92c5ab8b88864d200c6a3cde7c945a270c`. Local file operations accessed a real isolated temporary directory using the native-resource test factory. The factory wraps real `fopen` resources and counts ownership. No in-memory replacement for the filesystem or StreamReader was used.

| Suite | Executed result |
| --- | --- |
| Core standalone | 67 checks |
| Memory standalone | 3043 checks |
| Original integration regression | 17 scenarios, 3237 assertions |
| Local as root | 48 checks |
| Local as `nobody` | 52 checks |
| PHP syntax checks across the workspace | 60 files |

Tests exercise ordinary binary and empty files, range reads and EOF, line/chunk modes, limits, repeated/nested traversal, native directory entries, independent streams, generator disposal, PSR-17 factory failure cleanup, missing files and wrong types, symlinks, hard links, FIFO, invalid names, observed replacement of root, rejection of storage serialization/cloning, 16 MiB streaming, and permission errors under an unprivileged user. The memory backend identity regression was reproduced before its fix and passed afterward.

The Guzzle path was not available locally. No Composer solve, PHPStan result, PHP 8.5 run, mutation/coverage score, production throughput benchmark, hostile namespace race defense, or remote/local writable contract is claimed. Test counts overlap the original integrated suite and are not additive coverage metrics. This is a development snapshot, not a published release.

## Writable stage — additional executed checks

PHP 8.4.24, Linux, actual native filesystem, native-resource test factory, verified upstream ResourceStreamWriter source at `1d80b96c2a4f5a1c26d3697252c97e6ff0a3e19e` (all four source blob hashes match). Read-only regression: 48 checks as root, 52 as `nobody`. Writable suite: 80 checks as root, 82 as `nobody`, including the portable writable core contract, exclusive create/replace, old-reader inode preservation, failure after staging partial input, stream ownership, file copy/move, directory creation and nonempty deletion, reserved paths, symlink/hard-link/FIFO refusal, permissions, lock contention, and two independent writer processes racing to create one path. Exactly one worker created the path; the other observed the existing file. PHP lint passed. No Composer/Guzzle solve, PHPStan, mutation testing, fsync/crash durability, adversarial namespace race or PHP 8.5 execution was established by this offline fixture.

## Publication synchronization and bounded lock wait

PHP 8.4.24/Linux, actual filesystem, offline fixture using the pinned Componenta dependencies and native-resource test factory. Core: 67 checks; Memory: 3043 checks; combined core/memory regression: 17 cases, 3237 assertions. Local read-only: 48 checks as root, 52 as `nobody`; writable: 85 as root, 87 as `nobody`; publication synchronization: 27 under each user; lock wait: 11 under each user. Lint: 70 PHP files across the three packages. All executed checks passed.

The synchronization tests call real native `fsync` on file and directory handles and record publication ordering, including creation of an absent file. Failure injection at each of the three synchronization calls checks publication state, original or new file contents, and staging cleanup. A regression injects a runtime failure from the PSR-7 EOF check after one staged block; the previous version leaked the raw exception. The corrected version reports `WriteException`, preserves its cause and original contents, and leaves the input stream open. The lock tests verify expiration without consuming input, and eventual acquisition after an independent process releases the root lock. This does not measure throughput or prove persistence across actual power loss.

GitHub Actions reported successful PHP 8.4 and 8.5 jobs including Composer/test steps for the preceding core `2a8b8db`, memory `0fcfc92`, and local `c5eec29` commits. This is separate evidence for those revisions and their development dependency fixtures, not a registry-only stable solve or verification of the new changes on PHP 8.5. PHPStan and mutation testing remain unexecuted in this offline environment.

## Per-directory mutation coordination

Baseline `977e2b2` GitHub Actions succeeded on PHP 8.4 and 8.5. Local regression reproduced the global-lock defect: with an independent PHP process paused inside a write to `a/held`, writing `b/other` failed with `MutationBusyException`. The replacement passes the same deterministic process-barrier test. Independent file mutations in different direct parents (including a nested parent) complete while the first writer is still paused. Same-parent writes/deletes, cross-parent copy/move involving the locked parent, root-level mutations and directory changes still contend. The test verifies release after partial acquisition failure, same-parent deduplication, cross-parent transfer and lack of lock-file artifacts.

PHP 8.4.24/Linux, actual isolated filesystem, native-resource PSR test factory: read-only 48/52 checks (root/nobody); writable 85/87; publication synchronization 27/27; bounded lock wait 11/11; parallel mutation 42/42; mutation lock contract 21/21. All executed checks passed; 24 PHP files passed lint. The lock-contract test uses controlled time and fault injection with real native lock descriptors and successful native flock calls; it verifies a single five-millisecond retry budget across root and parent acquisition, stable inode order, reverse release, and cleanup failures before/after commit. No benchmark or fully per-file parallelism is claimed. New revision PHP 8.5, Composer and Guzzle checks depend on CI; the local environment cannot resolve GitHub or run Composer. No new release or registry-only solve is claimed.

## Directory tree mutation

Baseline `e8a1ede` GitHub Actions succeeded on PHP 8.4 and 8.5. Local regression on PHP 8.4.24/Linux with native-resource test factory and pinned upstream sources: Core 67 checks, Memory 3043 checks, combined regression 17 cases/3237 assertions. Local read-only 48/52 (root/nobody), writable 85/87, publication sync 27/27, lock wait 11/11, parallel 42/42, lock contract 21/21, new tree operations 125/128. Total Local 359/368; 28 PHP files linted. All executed checks passed. Guzzle is unavailable in the offline fixture; new-revision CI must verify the Composer/Guzzle/PHP 8.5 path.

Tree tests use native files and directories and real synchronization, including independent copies of binary, empty and 16 MiB files, checksum equality, empty subdirectories, inode-preserving move, existing streams across move, root/descendant/collision guards, rebased path overflow, unsafe entries and permission refusal, exclusive barrier contention, injected partial copy, failed final rename, failed staging cleanup, sync failures before and after publication and exact partial-deletion reporting. During development a full native copy of a regular file returned the expected byte count while EOF was still false; the implementation now probes EOF explicitly. No production throughput, mutation coverage, power-loss recovery, fully atomic recursive deletion or adversarial TOCTOU defense is claimed.

## Explicit staging recovery

Baseline `a54f772` GitHub Actions completed successfully. PHP 8.4.24/Linux, actual isolated filesystem, pinned Componenta dependencies and native-resource PSR fixture: read-only 48/52 (root/nobody), writable 85/87, publication sync 27/27, lock wait 11/11, parallel mutations 42/42, lock contract 21/21, tree operations 131/134, staging recovery 86/86. Total 451/460. PHP lint: 32 files. All executed checks passed.

Recovery tests terminate real child PHP processes with SIGKILL before and after publication for files and trees. Recovery is refused while the child holds the root barrier or shared topology lock, succeeds after process death for a verified marker, and preserves the published data. The tree-before case interrupts a partially copied native payload. Additional tests cover legacy names, missing or wrong markers, symlink/hard-link/FIFO refusal, unexpected entries, unsafe permissions, path grammar, bounded preflight, injected cleanup failures before/after partial deletion, idempotent retry, and marker-only remnants. Prior tree synchronization tests also cover the extra source-container fsync after publication. No power-loss test, adversarial namespace sandbox guarantee, Composer/Guzzle solve on this revision, PHP 8.5 execution, static analysis, mutation testing, or benchmark is claimed from the offline fixture.

## Native in-place append

PHP 8.4.24/Linux, actual isolated filesystem, pinned Componenta dependencies and native-resource PSR fixture: previous suites plus in-place append 56/60 checks (root/nobody). Total Local 507/520; 35 PHP files passed lint. Core 67 and Memory 3043 standalone checks passed; the combined Core/Memory regression passed separately. The append tests verify existing inode and permission preservation, empty-file creation and no-op, exact low-level data writes of three bytes to a 16 MiB file without staging, existing-reader visibility, injected short writes and subsequent failure, flush/fsync/close failures and their publication states, lock conflicts, invalid/unsafe paths, write-only access, permission denial and 64 intact records appended by two independent processes. The default atomic path remains covered by the original tests. No throughput benchmark, power-loss certification, registry-only stable solve, PHPStan or mutation score is asserted. The new revision needs its own Composer/Guzzle/PHP 8.5 CI evidence.

## Namespace synchronization and partial creation

Baseline `05be1b7` GitHub Actions completed successfully on PHP 8.4 and 8.5. The new namespace regression failed before implementation (cross-parent file move requested no fsync), then passed after the change. PHP 8.4.24/Linux, actual isolated filesystem, pinned Componenta dependencies and native-resource PSR fixture: previous suites plus namespace sync 147/147 checks (root/nobody). Total Local 654/667; 38 PHP files linted. Core 67 and Memory 3043 standalone checks, plus the 17-case/3237-assertion integration regression, passed. Guzzle was not installed in the offline fixture.

The new suite checks real directory fsync calls and exact order for file moves, directory moves, mkdir, unlink, rmdir, and recursive deletion; no-op and Atomic behavior; every sync failure position for multi-parent moves and recursive creation/deletion; partial native mkdir/rmdir failure; sync descriptor and lock cleanup failure; preservation of logical state and progress counts. Faults are injected in an isolated test process; successful operations call the native functions. No registry-only stable solve, latest-revision Guzzle/PHP 8.5 CI result, static analysis, mutation score, throughput benchmark or actual power-loss certification is claimed by this local run.
