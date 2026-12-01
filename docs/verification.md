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
