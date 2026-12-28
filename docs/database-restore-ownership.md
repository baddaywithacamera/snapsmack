<!-- SNAPSMACK_EOF_HEADER: Last non-empty line must be the canonical SNAPSMACK EOF marker. -->

# Who restores a SnapSmack database

SS-1570, 25 December 2026. One component puts a database back. The others
say so instead of reporting a restore that did not happen.

## The one path: the site's own Backup & Recovery

`core/recovery-engine.php` (`SnapSmackRecovery::importSqlDump()`, reached from
Backup & Recovery in the site admin and from `importRecoveryKit()`) is the only
code in SnapSmack that imports a database. It reads the `database.sql` that
`core/export-engine.php` writes into every recovery kit.

Proved on a real MariaDB server by
`tests/ss1570-database-restore-round-trip-mariadb-regression.php`: a seeded
blog is exported, restored into an empty database and back over a damaged one,
and every table's row count and the seeded rows match the original byte for
byte. A control with the comments removed from the dump is caught.

The restore guards (a snapshot before restoring, step-up, a typed target) live
on this path and are tested separately: `pre-restore-snapshot-fails-closed`,
`restore-requires-step-up-and-typed-target`, `kit-preflight-guards`.

## The desktop backup tool (SMACK UP YOUR BACKUP)

It restores files and media only. Before a restore it says "This restores files
and media only. The database will not be restored." and after it reports
`database_restored: false` with the same guidance, pointing at Backup &
Recovery in the site admin (commits 7d934676c and d7375fdb0, 14 Dec 2026;
`tools/smack-up-your-backup/tests/test_restore_zip_bounds.py`). It does not
import SQL, and it must not claim to.

## INSTANT REPLAY

Two parts. The challenge-and-execute panel is still a rehearsal on built-in
sample backups and a simulated test blog, and says so ("REHEARSAL ONLY").

The REAL test restore (27 December 2026, PM rooms 21962-21964) uses the path
above and no second importer. `tools/instantreplay/replay_core/local_test_blog.php`
makes a throwaway SnapSmack blog on this computer (a private MariaDB on a local
port, deleted afterwards), backs it up with `exportRecoveryKit()`, damages it,
brings it back with `importRecoveryKit()`, and compares every table, the
settings, every photo file by sha256, and the photos the blog serves over HTTP.
It can also take an owner's downloaded kit. Nothing on the internet is touched
and no site sign-in or key is used. Proved by
`tests/instantreplay-real-restore-mariadb-regression.php`.

A recovery kit carries the DATABASE ONLY: the manifest lists the photo files
but bundles none of them. The photographs come from the owner's file backup,
laid flat beside the unpacked kit, which is the layout `restoreImages()` reads.

## Hourly database dumps

The raw compressed hourly dumps uploaded to cloud storage (measured on 24
November 2026, about 334 MB an hour) are not made by any code in this
repository, and no tool here reads them: the recovery path expects a recovery
kit. Either the server job that makes them writes recovery kits, or it stops
uploading what nothing can restore. That job and the storage account are the
owner's; see SS-1570.

<!-- ===== SNAPSMACK EOF ===== -->
