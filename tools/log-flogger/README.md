# LOG FLOGGER

Reads the logs nobody reads.

Sean's five functions: **gather · sort by type and app · analyze · summarize ·
clean up unneeded** — plus the two that came out of the conversation: *is anyone
sharpening for SNAPSMACK*, and *an anonymous report to the SNAPSMACK project*.

## Why it is built around silences

From SNAPSMACK's own audit record, the damage has almost always been something
that **stopped happening**, not something that errored:

- **OPAUDIT 014** — the fleet cron had never been installed. Nothing errored.
- **replay-access-log-stats.php** — page hits never recorded for a year. No error.
- **PARADE's borders** — dead eighteen days. Not one log line.
- **Thomas the Bear** — missing from 28 of 31 skins since he was written.
- **OPAUDIT 017** — the one that *did* scream: one comment, 480,000 deliveries.
  The logs had it. Nobody was reading them.

Four of those five are invisible to a tool that only greps for ERROR. So this
one asks *what stopped happening* first.

## Command line

Built so Claude and Codex can work the logs without Sean present.

    python lf.py gather
    python lf.py analyze --quiet-days 14
    python lf.py probes /var/log/nginx/access.log
    python lf.py summarize --out summary.json
    python lf.py clean --summary summary.json            # dry run
    python lf.py clean --summary summary.json --apply    # for real
    python lf.py report --summary summary.json           # anonymous
    python lf.py report --summary summary.json --identify

`--json` on any command for machine-readable output.

## Website logs

Open **Web logs** in the desktop app or use the command line.

    python lf.py web example.com --source sftp --profile MySite
    python lf.py web example.com --source ftps --host ftp.example.com --user reader
    python lf.py web example.com --source local --directory ./logs
    python lf.py web example.com --source proxvox --host PROXMOX --proxvox-dir CLIENT --container 102

Use an existing SMACK UP YOUR BACKUP profile or enter the login for this run.
SFTP is the default. FTP over TLS verifies public certificates. For an unverified
certificate, enable the certificate prompt and confirm its fingerprint with the
host before accepting. Plain FTP is available only when explicitly selected and
requires confirmation before credentials are sent.

Discovery checks named logs under common Apache and cPanel folders. An explicit
directory, or repeatable `--access-file` and `--error-file` options, can select
other locations. Standard numbered, dated and gzip rotations are read. The
analysis uses common/combined Apache request records and Apache error severity.
Timing is reported when records include `duration_us=` or `duration_ms=`.
The report lists missing log types, days present and unparsed lines.

Web log access is read-only. Sources are not written to disk. Anonymous output
is the default. `--identify` shows the site, safe route names and referrer
domains while still omitting source addresses and query strings.

## The two safety rules

**Summarize before you delete.** The summary is what replaces the log. Cleanup
refuses to run on anything the summary has not covered, and refuses entirely
without a summary on disk.

**Anonymous is the default**, not an option you reach for. The report strips the
domain, every visitor IP, paths, query strings and anything key-shaped — then
checks the finished report for leaks before it will send.

## Tests

    .python-build/python.exe -m pytest tools/log-flogger/tests -q

<!-- ===== SNAPSMACK EOF ===== -->
