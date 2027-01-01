<!-- SNAPSMACK_EOF_HEADER: Last non-empty line is the canonical SNAPSMACK EOF marker. -->

# 5. Desktop apps

Facts supplied by Codex, 31 December 2026.

- The tools are in `tools/`, one folder each. SNAP HQ (`tools/hub/`) is the
  launcher that opens the others. Most are Python with Qt. OH SNAP
  (`tools/oh-snap/`) is Rust with Tauri, and needs Microsoft's WebView2 on Windows.
- Installed versions that day on the owner's PC: SNAP HQ 0.7.64, COLD SNAP
  0.7.80, SNAP SLAPPER 0.7.69, OH SNAP 0.3.11. LIVE.
- On Windows, SNAP HQ launches the installed programs from a folder per tool
  under `C:/snapsmack`. The list of paths is in `tools/hub/main.py`. SOURCE.
- Each tool has its own build recipe beside it, a `build.bat` or `.spec` file.
  `tools/DESKTOP-RELEASE-CHECKLIST.md` covers building, checking and recording
  an installed version.
- If a tool looks out of date, compare the version and file checksum SNAP HQ
  recorded with the installed file before rebuilding.

- **Two tools work on sample data.** LIVE, 1 January 2027. The installed KEYS
  PLEASE shows invented keys without saying so, and its revoke and delete buttons
  change nothing. Use each site's own API Keys page. A version that reads the real
  keys has passed review. It is not on `dev` and not installed. INSTANT REPLAY only rehearses a restore. Its window says so;
  its command line does not yet.

PLANNED: a public GitHub repository holding only finished downloads, one release
per tool and version with a checksum file. PLANNED: Linux versions.

<!-- ===== SNAPSMACK EOF ===== -->
