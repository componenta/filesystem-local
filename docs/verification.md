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
