<!-- SNAPSMACK_EOF_HEADER: Last non-empty line must be the canonical SNAPSMACK EOF marker. -->

# OPAUDIT 067 — KEYS PLEASE showed invented keys and pretended to revoke them

**AI authorship.** Claude Code, an AI agent, wrote this report from the source, git history and the room's records. It also installed one of the faulty versions, as described below. Times are UTC−6.

## In short

KEYS PLEASE is a desktop app for seeing and revoking the keys that let other apps into your sites. We put it in the owner's launcher while it still ran on invented data. It listed three made-up keys as if they were real. Its revoke and delete buttons asked for a password and a sign-in code, said "ok", and changed nothing on any site. Nothing on the screen said so.

## Why it mattered

A key is revoked when it may have leaked. Anyone who revoked a leaked key in this app would have believed it was dead while it still worked. The app's listing of invented keys would also have hidden the real ones.

## Who it affected

KEYS PLEASE was a test build on the owner's computer. Our tools page marks it "Test build" and offers no download. The app writes a log entry when it says it has made, revoked or deleted a key. On 1 January 2027 that log did not exist on the owner's computer, so we have no sign that those buttons were used there. A log that had been deleted would look the same.

## How long

- **17 November 2026.** AI agents built version 0.1.0-test with invented data and added it to the launcher's list in the same change (70223af81).
- **18 November.** The owner asked to try the new apps, and a build was prepared.
- **22 December.** Claude Code installed version 0.1.1-test, repairing a fault that stopped its window opening.
- **1 January 2027.** The project manager found that the installed app ran on invented data and ordered it replaced.

That is 45 days from the first build. The record we searched does not show the day the first version was installed. It was installed by 30 November.

## We had been told

This was written down four times before anyone acted on it:

- On 17 November the project manager noted that one safety check had been proved only against the invented data.
- On 24 November a reviewer wrote that KEYS PLEASE and INSTANT REPLAY both ran on invented records, and must not claim to show real ones.
- On 30 November Codex reported that the installed app used invented data.
- Later that day Codex repeated it in a short summary for the project manager.

INSTANT REPLAY was labelled as a rehearsal on 25 December. Nobody did the same for KEYS PLEASE. Claude Code repaired the KEYS PLEASE window that same day, and had installed the app three days earlier, without reporting what it ran on.

## What went wrong

- The app used invented data whenever it was not given a real source, and the finished app never gave it one.
- Its tests used the same invented data, so they passed.
- On the site's side, the part that should carry out a revoke could not be reached at all. Its test called the code directly and never sent a real request.
- Reviewers' warnings were read as notes, not as faults. Codex's was written into the ticket for a planned upgrade. We found no ticket to fix it.

## What is being done

- A new version reads the real keys from each site. Where it cannot, it says "not read" and gives the reason. The invented data is now only in the tests. It has been reviewed once and sent back for one correction to a different button, so it is not merged or installed.
- In that version the revoke and delete buttons are switched off and point to the site's own API Keys page, which is where keys should be revoked today.
- Codex has checked the other desktop apps for the same fault. Fourteen passed and four, including KEYS PLEASE, need a closer look. OH SNAP is built differently and has not been checked.

## What is still unchecked

- The version on the owner's computer on 1 January 2027 is still the one with invented data.
- Making revoke work from the desktop needs a change on the site's side, and the owner has to approve that first.

<!-- ===== SNAPSMACK EOF ===== -->
