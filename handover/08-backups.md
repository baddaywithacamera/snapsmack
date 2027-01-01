<!-- SNAPSMACK_EOF_HEADER: Last non-empty line is the canonical SNAPSMACK EOF marker. -->

# 8. Backups and recovery

Facts supplied by Codex, 31 December 2026.

| What | When | Where |
|---|---|---|
| Site files | Daily, 02:00 | Off the premises, with a storage company (section 9) |
| Databases | Hourly | Destination of each copy NOT CHECKED |
| Fediverse service files | Daily, 02:30 | Off the premises |
| Whole containers | Schedule NOT CHECKED | Backup storage on the virtualization host is active |

Times are the virtualization host's own local time. They were read from the configuration. Whether the newest copy is
complete, and how old it is, was NOT CHECKED.

If a run fails: read its log, then find the time and size of the last complete
copy, then test that copy on a spare site.

## Restoring one site

Every site can export a **Recovery Kit** from Boring Ass Stuff → Backup &
Recovery. It holds the database and a list of every file with its checksum. It
does **not** hold the photographs. Keep the original photo files as well.

To restore: make a fresh site, put the photo files back where the kit's list
says, sign in, and import the kit on the same page. It asks for your password, a
two-factor code, and the site's address typed out. It replaces what is on that
site. Some saved secrets are blanked in the kit on purpose, so mail and service
keys must be typed in again afterwards.

Last proven 31 December 2026, on a throwaway site with a real MariaDB: posts,
comments, photo records and four photographs came back, and the files were
identical. The same kit without the photo files did not bring the photographs
back. That test is `tests/instantreplay-real-restore-mariadb-regression.php`. It
is not proof that any particular live site has been restored.

<!-- ===== SNAPSMACK EOF ===== -->
