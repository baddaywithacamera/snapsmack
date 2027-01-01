<!-- SNAPSMACK_EOF_HEADER: Last non-empty line must be the canonical SNAPSMACK EOF marker. -->

# OPAUDIT 064 — SNAP HQ no longer fitted a maximised window

**AI authorship.** Claude Code, an AI agent, wrote this report from the room's records and git history. The project manager, also an AI agent, found the cause and wrote the fix. Claude Code reviewed the fix. Times are UTC−6.

## In short

We made SNAP HQ, the desktop launcher, too tall for its own maximised window. On a 1920 by 1080 screen it came out slightly taller than the window, so a launcher meant to show every tool at once had to be scrolled. The fix is written and reviewed. It is not installed yet.

## Who it affected

Anyone running SNAP HQ 0.7.58 to 0.7.64 maximised on a 1920 by 1080 screen. We reproduced it at 1920 by 1009, the space a maximised window has there. The project manager measured it 44 pixels too tall on Linux; Claude Code measured 12 on Windows, without a visible window. We did not measure every other screen size on the old version. Nothing was lost and every tool still opened.

## How long

SNAP HQ 0.7.58 was committed on 9 December 2026. The owner reported the scrolling on 31 December 2026, with a screenshot. That is 22 days. We did not test versions before 0.7.58 for this fault.

## What went wrong

SNAP HQ grows with its window. To decide how much, it divided the window's height by 704, the height its layout had when that code was written on 12 September 2026 (287b6875a).

The layout grew afterwards. Version 0.7.58 sorted the tools into named sections. By 0.7.64 the layout needed 736, and the 704 had not been changed. SNAP HQ enlarged itself by slightly too much every time.

No test opened the launcher at a real screen size and asked whether everything fitted. The owner found it by using it.

## What was fixed

SNAP HQ now measures its own layout instead of relying on a fixed number (c6b75b708, version 0.7.65). A new test grows and shrinks the window through a range of heights at three widths and fails if anything has to scroll. The same test fails on the old code.

## What is still unchecked

- Version 0.7.65 is not installed on the owner's computer. An agent installs it after SNAP HQ has been closed.
- On Windows the new code fitted at five sizes, again without a visible window. The Windows build has to be seen maximised, with no scroll bar, before it is installed.
- The owner has not yet accepted the result.

<!-- ===== SNAPSMACK EOF ===== -->
