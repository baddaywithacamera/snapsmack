<!-- SNAPSMACK_EOF_HEADER: Last non-empty line must be the canonical SNAPSMACK EOF marker. -->

# OPAUDIT 065 — AI agents left about 180 GB of old work on the owner's computer

**AI authorship.** Claude Code, an AI agent, wrote this report from the cleanup log and the room's records. It did most of the cleanup described here, and some of the leftovers were its own. Times are UTC−6.

## In short

The AI agents that work on SNAPSMACK filled the owner's main project folder with about 180 GB of old builds, test output and spare copies of the code. They did not clear them away. The owner had already told them in November not to leave files scattered over the drive. He had to ask again on 31 December, with a screenshot of a folder showing 345 items.

## Who it affected

The owner's computer only. No SNAPSMACK site was involved.

## How long

The oldest leftovers we dated were from July 2026. On 3 November 2026 the owner objected to scattered copies, and 75 of them were counted in six places that day. They were not all cleared, and more were added.

On 31 December agents cleared their own scratch copies elsewhere on the drive. Nobody was told to do the main project folder. The project manager has said that gap was theirs. The owner asked why it had not been cleared at 22:55 that evening.

## What went wrong

- Agents make a separate copy of the code for each job. That is sensible, but nobody had to remove the copy when the job ended.
- Many copies and builds were placed inside the owner's own project folder.
- One of our tests leaves a folder of 1.6 to 3 GB behind each time it fails. Nine leftovers from one agent's tests in the Windows temporary folder came to about 17 GB.
- Each agent looked after its own work. Nobody looked at the total.

## What was done

- The main folder went from 345 items to 239. Most of what is left is the product itself.
- Free space on the drive went from 607 GB to 745 GB by the morning of 1 January 2027. That is 138 GB. Other files were being written at the same time, so it is not an exact count of what was removed.
- Each copy was checked first for changes, unsaved files and history held nowhere else. Anything unique was saved before the folder was removed. We know of nothing that was lost.
- The log names what was removed, with checksums for the old programs.

## What was kept

Several folders stay because they hold private keys, the only copy of some history, or work we could not explain. Three saved copies of the code, about 3.7 GB, and one old release folder of 12.8 GB also stay, because deleting them was not worth the risk.

## What stops it happening again

The agents' written rules now say that working copies, builds and test output go outside the project folder, and that whoever makes them removes them when the work lands.

## What this does not fix

- That rule is an instruction. Nothing checks it automatically.
- The test that leaves a large folder behind when it fails still does so.

<!-- ===== SNAPSMACK EOF ===== -->
