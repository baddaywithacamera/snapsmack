#!/usr/bin/env bash

# SNAPSMACK_EOF_HEADER
#     # ===== SNAPSMACK EOF =====
# Last non-empty line of this file MUST match the line above.
# Missing or different = truncated/corrupted. Restore before saving.


# ─────────────────────────────────────────────────────────────────────────────
#  Smack Up Your Backup — build entry for Git Bash (SS-1419)
#
#  SUYB ships one release build: the Windows onedir bundle that build.bat makes
#  from smackupyourbackup.spec, verifies, installs, trusts and records for
#  SNAP HQ. This script used to auto-increment the version and build a separate
#  one-file exe under a name nothing launches. It now runs build.bat, so there is
#  one build path. There is no Linux or macOS release build of SUYB.
# ─────────────────────────────────────────────────────────────────────────────
set -euo pipefail

case "$(uname -s)" in
    MINGW*|MSYS*|CYGWIN*)
        # A full Windows path: a bare "build.bat" was not found by cmd.exe when
        # started from Git Bash (measured 2026-12-25).
        exec cmd.exe //d //c "$(cygpath -w "$(cd "$(dirname "$0")" && pwd)/build.bat")"
        ;;
    *)
        echo "SUYB release builds run on Windows only: use tools/smack-up-your-backup/build.bat." >&2
        exit 1
        ;;
esac
# ===== SNAPSMACK EOF =====
