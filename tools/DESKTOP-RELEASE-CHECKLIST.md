# Desktop tool release checklist

For the agent assigned to build and install a SNAPSMACK desktop tool
(AGENTS.md: "the assigned agent builds and installs them at the path SNAP HQ
launches"). Sean never builds a desktop tool. A release is not finished until
every step below is done and posted in Brain Trust with PASS, FAIL or NOT
CHECKED.

1. **Source.** Build from a commit that is on GitHub `dev` (or the reviewed
   branch the PM approved). Record the full 40-character commit.
2. **Version.** Up by exactly one from the installed version. Never revert a
   version, and keep the tool's icons.
3. **Tests.** The tool's own tests pass on that commit.
4. **Build** the executable from that commit.
5. **Parity gate.** Where the tool has a built-executable parity gate (COLD
   SNAP: `tools/coldsnap/parity_capture.py`), it passes against the built
   executable, not the source.
6. **Install** at the exact path SNAP HQ launches. Replace the old executable.
   Do not keep a previous-executable copy (Sean, 26 November 2026; this
   overrides the backup wording in AGENTS.md). Close only a process you
   started; never kill a tool by name, because Sean may have it open.
7. **Trust and record.** One command writes both the launch pin and the
   build record (SS-1891); it refuses to run without a version and commit:
   - `python tools/hub/trust-installed-exe.py <installed exe> --version <v> --commit <sha>`

   (`--version-from-exe` reads the exe's FileVersion; `--commit-from-git`
   uses HEAD and refuses if tracked files differ from it.) SNAP HQ's tile
   must then show the new version and commit, never "unknown build".
8. **Screenshot refresh (SS-1892).** Capture the INSTALLED executable from
   step 6, not a source run, without taking over Sean's screen. Show the new
   build and the UI the release changed. Keep any redaction the previous
   screenshot had (site names, keys, personal photos); never publish a real
   API key, password or private address. Then replace the image in BOTH
   slots on snapsmack.ca:
   - the tool's card on Desktop Tools (`projects/snapsmack-ca/tools.php`), and
   - the tool's own page, where it has one.

   Use a new file name carrying the version (for example
   `img/snap-hq-0.7.61.png`) and update the alt text's version, so a cached
   old image can't pass for the new one. Publishing snapsmack.ca stays on its
   own approved path; this step prepares and verifies the change. If the
   release did not change anything visible, say so and skip the capture: that
   counts as done.
9. **Readback.** A second agent (normally Codex) confirms the installed
   SHA-256 matches the record and the screenshot shows the new build in both
   slots.
10. **Changelog** entry for the tool, and the room post: branch, commit,
    installed SHA-256, checks, and what was not checked. Owner acceptance is
    Sean's and is reported separately from code and install verification.

<!-- ===== SNAPSMACK EOF ===== -->
