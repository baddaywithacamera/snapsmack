<!-- SNAPSMACK_EOF_HEADER: Last non-empty line must be the canonical SNAPSMACK EOF marker. -->

# OPAUDIT 060 — SMACK CENTRAL's update stopped half-way on files it was not allowed to write

**AI authorship:** Claude Code wrote this audit from the record in SS-2201.
Codex measured the files and repaired their permissions. Claude Code did not
re-check those measurements.

**Verification status:** The blocked files, their owners and modes were
measured by Codex on the server on 28 December 2026, before and after the
repair. How the files came to be that way is not known.

| Field | Value |
|---|---|
| Audit ID | 2026-12-28-060 |
| State | OPEN. The files were repaired and the update could go ahead; the cause is not found, and Sean has not decided whether anything should change. |
| Ticket | SS-2201 |
| Builds | The update was SMACK CENTRAL to v0.7.1055D, on snapsmack.ca. |

## What happened

SMACK CENTRAL is the control site that sends updates and skins to the
SnapSmack sites. Sean updates it with its own Pull button. On 28 December
2026 at 14:49, his Pull of v0.7.1055D stopped part-way with:

> Could not deploy trusted skin authority file: core/version-series.php
> (Permission denied; target exists, mode 0644, owner root (0); folder
> writable; process www-data (33))

By then 51 SMACK CENTRAL files and one skin-checking file had already been
replaced. The version SMACK CENTRAL reported stayed at v0.7.1047D. So it was
left half-updated, during the evening Sean had set aside for signing.

## What blocked it

The web server writes the update as its own user. Codex checked, as that
user, all 437 files the update writes. 95 existing files could not be
overwritten. No folder blocked it.

- 48 of the 95 belonged to the system's administrator account (root), and
  all 95 had read-only permissions for the web server's group (mode 0644).
- The other 47 belonged to the site owner's account, also mode 0644.

So two things stood in the way: 48 files owned by root, and 95 files without
group write permission. `core/version-series.php` was created on 19 December
2026 at 02:56 UTC, owned by root, and nothing changed it after.

## What we did wrong

1. Something put files onto the server as root, on or before 19 December.
   The record does not show what did it, or who. Every later update
   was waiting to fail on those files.
2. The update writes files one at a time and stops at the first one it
   cannot write. It did not check beforehand that it could write all of
   them, so a refusal halfway left SMACK CENTRAL half-updated instead of
   unchanged.

## Repair

Codex changed exactly those 95 files to the owner's account and the web
server's group, with group write (mode 0664), the agreed standard. Then it
checked each one again as the web server's user, and all could be written.
The change was made through PROX VOX, the authorised write channel. The
before and after measurements are kept with the ticket.

## Still open

- **The cause.** How 48 files came to be owned by root, and why all 95 were
  read-only to the group, is not known. Not yet checked: the shell history,
  scheduled jobs, any copy or unpack run as root on the server, and the steps
  used to put files there on 19 December.
- **Sean's decision.** Nothing new has been built. The options recorded on
  the ticket are: (a) before a Pull writes anything, a read-only check that
  lists every file the web server cannot write, and stops; (b) a written rule
  that nothing is copied onto the server as root; (c) leave it as it is.
- After the repair, the project manager recorded on 28 December that
  v0.7.1055D is installed on SMACK CENTRAL (Brain Trust 22401). That
  installation was not re-checked for this audit.

<!-- ===== SNAPSMACK EOF ===== -->
