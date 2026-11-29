<!-- SNAPSMACK_EOF_HEADER -->
# OPAUDIT 043 — Two library renames and a new Skin Packager requirement

28 November 2026. Draft for independent review.

## What changed

On 25 November at 16:43 Edmonton time, the Codex seat changed the existing Media Library label to Asset Library under SS-1589. The change was made in commit 6fe29d848831d1fd699a68ff08f8bbb4ef16a22c and first shipped in 0.7.1005D. The sidebar still linked to the same smack-media.php page. The change also reached the page title and heading, help, and the settings picker. It did not rename the route or change the library data.

Git uses the owner's shared author identity. Codex identified the commit as its own work in Brain Trust 7812. The previous label is present in the parent and the 0.7.1003D tag. The earliest containing tag is 0.7.1005D. The PM confirmed it was deployed in Brain Trust 7993 and 7997. The old public ZIP is no longer available for direct readback.

The same commit changed Media Gallery to Post Photo Gallery in the sidebar, the page title and heading, help, and the long-post gallery button tooltip. It first shipped in 0.7.1005D. The owner first saw the renamed gallery on 28 November and chose to keep it. The PM recorded his decision in Brain Trust 9590. The owner accepted the name after deployment and said he should have been asked first.

On 25 November, commit `dd5f5bcd75816789f6d8777937eaa8b7c3222ef2` changed the Skin Packager. Package Skins previously supplied `dev` automatically, and Fetch One Skin offered `dev` or `master`. The change left two required SHA fields empty, so the owner had to find and enter a full commit SHA to fetch skins. The same change introduced the check against the selected commit's skin version baseline. The earliest tag containing the source change is for 0.7.1004D. Smack Central is installed separately from the CMS ZIP. Brain Trust 9436 records verification of the installed packagers, and the owner reported the empty fields in Brain Trust 9582.

## How it passed review

Brain Trust 7797 assigned SS-1589 to distinguish the two library destinations. The owner explicitly chose a separate Fediverse section name in 7800. I found no record of the owner choosing Asset Library. Codex chose that wording during implementation and used it consistently across the affected screens.

Muse checked the rendered navigation and label consistency in 7823. The PM approved the reviewed batch merge in 7832. Neither review asked the owner to approve the specific replacement. Codex treated the instruction to distinguish the destinations as authority for the new wording. The owner reported the difference on 28 November in 9522 and asked to put the original name back.

The Skin Packager review checked source and version pinning. It did not put the extra step in both fetching forms to the owner. Pinning to one commit and obtaining that commit automatically are compatible. The owner asked for the automatic step back.

## Correction

The owner directed that Media Library return on the sidebar, page title, heading, help and picker. Keep the existing route and functionality. The PM assigned the source correction to Gemini and independent review to Muse for 0.7.1013D. At filing, the correction was assigned and no live restoration had been verified.

The Skin Packager repair at `65a971feebb25108b6380eb06670c337f0cd39a1` pre-fills both forms with the full current `dev` SHA and displays its short SHA and subject. The selected commit remains editable, and the original version-baseline check still runs against it. Both fields and lookup failure passed local browser tests. Muse approved the change in Brain Trust 9592. Live installation was pending at this revision.

## 14-day admin navigation lookback

The review covered the main and Photo Challenge admin sidebars, plus the affected destination pages, from 14 to 28 November. The table records the other label changes found during that period and whether the owner subsequently ruled on them.

| Before | After | Status |
| --- | --- | --- |
| Companion Tools | Desktop Tools | Owner chose to keep the new name after deployment (9599). |
| Push It | Fleet Settings Push | Owner chose to keep the new name after deployment (9599). |
| Push & Tools | Fediverse Publishing Tools | Owner requested an explanation before deciding (9599). Both names refer to the same page and controls. |
| Signals | Comments | Photo Challenge sidebar only. Owner chose to keep the new name after deployment (9599). |
| Federation | Portal | Photo Challenge sidebar. Owner ordered the original label restored (9599), because Portal reads like Gateway. Source correction assigned and live change pending. |
| Fediverse Config / Fediverse | Set up by the Feds | Owner chose the name in 7800. A subtitle was also added and later removed in `f19c9036`. |
| Pixelfed | Pixelfed Gateway | Photo Challenge sidebar aligned with the main sidebar, where `96d6d94c` had changed Mastodon and Pixelfed to Mastodon Gateway and Pixelfed Gateway. The owner later affirmed Gateway in OPAUDIT 038. |
| Contest & Feed | Photo Challenge | Also moved. Restored in OPAUDIT 037. |

Interactions and Community changed positions without a name change. The separate Pixelfed Client entry was added and later removed under OPAUDIT 038. My Profile is a new destination. The lookback does not verify live wording on every site.

## PROX VOX required job attachment after authorization

The owner directed that one TOTP open a 24-hour window for general shell, SQL and file access, subject to the approved four-file secrets blocklist. He did not ask for a pick list or an authorization per job. This repeated the ruling already recorded in OPAUDIT 042.

At 21:41 on 28 November the owner authorized the updated host writer. The launcher held a valid 24-hour session inside its own process. It gave Codex no way to use that session for operations assigned after the window opened. Codex had built an action picker instead of access to the open session. The owner was told no jobs were attached, and the queued work did not run. The interface also kept a specific Preview The Artist button in the general authorization window.

This was the second time that day the implementation delivered narrower access than the owner had authorized. The earlier launcher had offered a one-file workflow. The result in both cases was an unnecessary barrier after the owner had already authorized the work.

The launcher correction at `3f8ab1c87a49c29b341183c199a0614bdb73c2ce` adds a local connection for the same Windows account to use the open session without job attachment. The tests covered separate processes, operation routing and rejection after revocation. Muse review and live verification were pending when this was written. The already running launcher had no such connection, so it remained open without running the queued writes.

### Live verification exposed a third gap

Muse passed the replacement launcher (9681). The owner then entered his 32nd code of the day. From the new window Codex verified a full 24-hour grant, live SQL and file reads, a temporary host file write and readback, and a database update preview. Those checks required no further interaction from the owner.

The same session still could not run the assigned McCormick writes. Both the Proxmox host shell and the CT 102 shell disconnected after requesting a terminal. The SQL writer accepted only a one-column update and refused even the first signature preview because the table requires a wider backup. All 14 signatures were still unset on readback. The Engagement Shoot page, portfolio mosaics and menu transaction also remained pending. No site files or rows changed.

The PM assigned a reviewed repair covering the Proxmox terminal handshake and transactional SQL with a table backup taken before the write (9742). Verify both against a real disposable target before claiming the open window can run those jobs.

### Follow-up: request size limits

The owner was not told that PROX VOX bounds how much data a single request can carry. The standard session request reader is limited to 8 KiB. The reviewed host writer revision e3c18a06 gives the attested database preview and write routes a separate 64 KiB limit. The limits are per request. An oversize rejection does not expire a valid 24-hour authorization.

While preparing the McCormick caption repair, Codex submitted all 20 complete post bodies and their compare-and-set values in one preview. The request exceeded the attested limit and was refused before any change. Calling that an 8 KiB database limit was inaccurate. Codex then previewed one post at a time using the same open session. All 20 previews passed, including the 11 that exceed 8 KiB. The exact caption matching still required independent review. No caption changes had been made at this point.

Separately, the existing session completed the 14-signature update and the 22-operation portfolio/menu transaction. Both had backups and verified readbacks. The owner did not enter another code for those transactions or the caption previews. The owner decides whether the size limits stay.

For a future label or workflow change, record the current behaviour and the proposed behaviour in the review request. Get the owner's approval for exact wording and any new required input before shipping.

<!-- ===== SNAPSMACK EOF ===== -->
