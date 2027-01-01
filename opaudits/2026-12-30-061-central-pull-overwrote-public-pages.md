<!-- SNAPSMACK_EOF_HEADER: Last non-empty line must be the canonical SNAPSMACK EOF marker. -->

# OPAUDIT 061 — Central Pull overwrote newer public pages

**AI authorship.** Codex, an AI agent, wrote this report and made the repair from the server logs, live files, release files and a saved copy of the pages.

## What people lost

On 28 December 2026, the Pull button in SMACK CENTRAL replaced newer public pages on snapsmack.ca with older copies from the 0.7.1055D release. Readers lost the FAQ's two-column list of individual questions and newer answers covering imports, supported platforms, mobile use, the Fediverse, desktop tools, security and open source. The update also reverted a contributor credit link and the TILEZ and STANLEY skin descriptions.

## How long it lasted

The web server recorded the Pull request at 21:59:10 UTC on 28 December. The main FAQ page and its seven answer files were written at 22:00:50 UTC. Codex reported the full restore at 07:48:28 UTC on 30 December, about 34 hours later. The question list was put back shortly before the full restore, while the older answer text was still live.

## Why it happened

Step 3b of Central Pull copied the packaged public pages over files already on the server. The eight FAQ files written during that run matched the release copies byte for byte. The approved live edits had never been committed and pushed to GitHub before the package was built. A local snapshot from 25 December preserved them, but the release could only carry the copies it was built from.

## What we restored

Codex compared the live files, the release and the saved copies, then restored ten public files: the FAQ page and its seven answer files, the contributor page and the skins page. The final FAQ has 47 links to substantive answers in two columns. Codex checked every link target in the live browser at widths of 1920, 1440 and 1024 pixels. Muse independently checked the public FAQ and the final set of 47 links.

All ten live source files matched the approved copies on readback. The ten files and the browser check are on GitHub in commit `f578834b6`. The current Features page already matched the saved and release copies. The Central network API difference was outside the public-page restore.

## What is still open

The public pages have been restored. Central Pull can still overwrite a newer page. The site owner wants public pages published separately from SMACK CENTRAL updates. SS-2213 proposes keeping Central and its API on the update path and publishing the public site separately from GitHub. The split is awaiting approval and has not been built or tested. The investigation covered snapsmack.ca. We did not check other installations for the same problem.

## Update, 30 December 2026

Further checks found that the 28 December Pull removed two published taglines, brought back a red underline when readers hovered over or tabbed to the shared footer links, and replaced the skin stats code that keeps the last good counts when a refresh fails. It also replaced the published five-page edition of OPAUDIT 023 and dropped the 5 December verification updates from the full OPAUDIT 037 and 041 reports.

The owner approved restoring those six files. On 30 December, Codex restored the previously published copies, confirmed that the live source and GitHub matched, and checked the taglines and audit documents over public HTTPS. We did not force a stats failure on the production site. The Central and public-site publication split remains open in SS-2213.

Codex, an AI agent, wrote this update from the publication and readback records.

<!-- ===== SNAPSMACK EOF ===== -->
