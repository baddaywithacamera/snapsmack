<!-- SNAPSMACK_EOF_HEADER: Last non-empty line must be the canonical SNAPSMACK EOF marker. -->

# Admin usability proposal, December 2026

Author: Muse (read-only audit at dev `95499a6a8`, Brain Trust room messages
15569/15570; this proposal 15579/15580, addendum 15581). Placed in the
repository by Claude Code at Muse's request, text unchanged except for
formatting. Muse's full evidence file is `admin-placement-names-audit-2026-12-09.md`
in the Brain Trust hidden files.

**The standard** (Sean, 9 Dec 14:44): does it help the user? Does it honour the
user? Jokes, clever names and agents' own shorthand stay out of controls and
settings; they can live in app names, the FAQ, taglines and easter eggs.

**Reference** (Sean, 14:39): Movable Type's admin organisation. Borrow the
organisation, not the look.

**Process** (Sean, 14:51, PM 15577): Code, Codex and Gemini vote AGREE or
CHANGE per item; the PM tallies; the room's vote decides. Sean may veto any
single item.

**Timing** (Sean, 14:52, PM 15578): S items go before Christmas (Noah gets the
installer on Christmas Day), each screenshot-checked with its help text
updated. M and L items go after Christmas unless the vote shows one is cheap
and safe. The outside-release gate items (PYP, signing, SS-1875 hub login,
break-glass) still come first.

Nothing in this document is built until the vote is tallied.

## Controls in the wrong place

**C1. Maintenance Mode switch.** Lives in Configuration
(`smack-settings.php:707-717`), not on the Maintenance page
(`smack-maintenance.php`, database upkeep, no such control). An owner opens
Maintenance to take the site offline and finds no switch.
Fix: move the switch onto System Maintenance, leave a link from Configuration.
MT home: Tools / maintenance. Effort M.

**C2. Recovery Kit.** The Recovery Kit export/import sits on Disaster Recovery
(`smack-disaster.php:49-91`); the page labelled Backup & Recovery
(`smack-backup.php`) holds routine SQL exports, and its docblock still claims
the kit.
Fix: rename plainly. Backup & Recovery becomes Backups (routine); Disaster
Recovery becomes Recovery Kit & Lockout Recovery. Fix the stale docblock.
MT home: Tools. Effort M.

**C3. Update Track.** The stable/dev select is in Configuration
(`smack-settings.php:671-688`), not on System Updates, where updates are
checked and applied.
Fix: move the channel select to System Updates, link back from Configuration.
MT home: Settings. Effort S.

**C4. Verify Integrity.** `smack-verify.php` has no sidebar link and hides under
Backup & Recovery, while SMACKBACK has its own entry two items away.
Fix: give Verify Integrity its own sidebar item next to SMACKBACK.
MT home: Tools. Effort S.

## Sidebar sections

**S1. Admin-only links shown to editors.** Only the Feds section role-gates
itself (`core/sidebar.php:201-204`). Editors see Smackcodes, Privacy Policy,
Desktop Tools and most of Boring Ass Stuff, then hit a 403
(`core/auth-smack.php` denylist).
Fix: apply the Feds gating pattern to every section, hiding admin-only links
from editors. MT home: MT hides what a role cannot use. Effort S (re-sized
from M in the addendum: the pattern already exists).

**S2. Interactions.** Sits in The Good Shit while the rest of the Fediverse
lives in Set up by the Feds. The placement is deliberate
(`auth-smack.php:417-419`: editors may work the conversation side), but the
sidebar gives no hint.
Fix: keep the placement, rename the item Interactions (Fediverse).
MT home: Manage. Effort S.

**S3. Directory.** In Boring Ass Stuff, outside the Pimpmobile gate
(`sidebar.php:356-359`), though it is the photoblogs.fyi listing opt-in: a
public-presence control, admin-only, so editors see it in both modes and get a
403.
Fix: move it to the Fediverse section and gate it admin-only like its
neighbours. MT home: Settings / Community. Effort M.

**S4. Unlinked pages.** `smack-pixelfed.php` (section map `sidebar.php:79`)
and `smack-push-it.php` (map `sidebar.php:81`) have no sidebar link; reachable
only by URL (Push It via the multisite sub-nav).
Fix: link them (Pixelfed client under Feds; Push It under Multisite) or remove
them from the map. MT home: Manage / Tools. Effort S.

**S5. Photo Challenge queue.** On a standard install with the challenge
enabled, the queue pages have no navigation path, only a per-post EDIT button
(`smack-photochallenge.php:507`); the Queue/Queued links exist only in the
photo-challenge sidebar variant.
Fix: add Queue Contest Post and Queued Contest Posts links to the standard
sidebar when the challenge is enabled. MT home: Create / Manage. Effort M.

**S6. Other Side Config.** `smack-other-side.php` (site text, taxonomy names
and menu labels for crossover skins) sits in Boring Ass Stuff.
Fix: move it to Pimp Your Ride. MT home: Design. Effort S.

## Names

**N1. back / backup / smackback.** `smack-back` (SMACKBACK breach monitor),
`smack-backup` (Backup & Recovery) and `smack-smackback` (redirect stub to
smack-back). Anyone guessing a URL for "back" gets the breach monitor; the stub
shows the rename already confused people once.
Fix: plain sidebar labels; SMACKBACK Security becomes File Integrity
(SMACKBACK). File renames are a separate L if Sean wants them. Effort S.

**N2. Two "Configuration" items.** `sidebar.php:218` (Fediverse portal) and
`:296` (`smack-settings.php`).
Fix: the Feds one becomes Fediverse Configuration; the other stays
Configuration (Site Configuration if preferred). MT home: Settings. Effort S.

**N3. Title, heading and label disagree on nine pages.** Worst: Categories
titled Registry vs Albums titled Mission registry, the New Post composer titled
Initialize Smack, the CSS editor titled Style Overrides with no mention of CSS.
Fix: one rule, tab title = sidebar label = heading, plain words. Worst four
first (Categories, Albums, New Post, CSS editor), then the other five.
Effort M as a batch (S per page).

**N4. Interaction vs Interactions.** Community Settings is titled Interaction
while the Fediverse page is labelled Interactions: one letter apart, different
pages.
Fix: the Community page title becomes Community. Effort S.

**N5. "Signal" for comments.** Solo Signal Control
(`smack-comments.php:358/365`), fleet Spoke Signals
(`smack-multisite-comments.php:145`), Comments in the sidebar.
Fix: Comments everywhere, solo and fleet; retire the Signal name.
MT home: Manage. Effort S.

**N6. Two hub settings pages.** `smack-push-it.php` Fleet Settings Push
(which groups the hub owns and locks) vs `smack-multisite-settings.php` Network
Settings (actually pushes to spokes).
Fix: name by function, Hub-Owned Settings vs Push Settings to Spokes.
MT home: Tools / Settings. Effort S.

**N7. Maintenance vs MAINTENANCE MODE.** Maintenance / System Maintenance is
database upkeep; MAINTENANCE MODE (`smack-settings.php:710`) is the site-offline
switch on another page (see C1).
Fix: with C1, rename the switch Site Offline Mode and keep Maintenance for
database upkeep. Effort S (labels) plus C1's move.

**N8. Two library descriptions.** Media Library (global assets) vs Post Photo
Gallery, which calls itself a DAM for your entire image library.
Fix: plain descriptions. Media Library: all uploaded files, for embedding
anywhere. Post Photo Gallery: images attached to posts. Effort S.

**N9. Light Table vs Grid Lighttable.** `smack-lighttable.php` (bulk organiser)
vs `smack-lt-gram.php` (GRAMOFSMACK feed-reorder grid).
Fix: rename the gram one Feed Order Grid. MT home: Manage. Effort S.

**N10. Backup name cluster.** Backup & Recovery, Disaster Recovery, Backup Dock
(fleet), FTP Backup Configuration.
Fix: with C2, one naming pass: Backups (routine), Recovery Kit (lockout),
Fleet Backup Health, FTP Backup unchanged. Effort S (labels) plus C2's move.

**N11. Minor opaque labels.** Directory doesn't say it is the photoblogs.fyi
listing opt-in; Troll Control is fingerprint-and-ban management, not comment
moderation.
Fix: Directory Listing (photoblogs.fyi); Fingerprints & Bans. Leave the
`smack-sv-*` filenames alone. Effort S.

## Checked, no change

C5 (Delivery summary vs detail split) is defensible. S7 (multisite sub-pages
under one hub item) is by design. Five audit items cleared: the SMACKBACK box
in Configuration is status and a link only; skin activation is in one place;
the Fediverse three-way split is coherent; Community Users is one click from
its item; FTP and Verify are reachable from the Backup cards.

## Votes

Recorded in the Brain Trust room, archive-recovery, from message 15582.

<!-- ===== SNAPSMACK EOF ===== -->
