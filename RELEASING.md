<!--
  SNAPSMACK_EOF_HEADER
  Last non-empty line must be the canonical HTML-comment SNAPSMACK EOF marker.
-->

# SnapSmack Release Workflow

This is the authoritative versioning and release policy. If an older continuity
note, handoff, comment, or instruction conflicts with this file, this file wins.

## Development release sequence

- The operator-confirmed deployed baseline is `0.7.836D`. The next permitted development release is `0.7.837D`.
- `0.7.826D` and `0.7.830D` through `0.7.835D` are declared gaps in the append-only release ledger. They must never be retagged, packaged, backfilled, or reused.
- Several fixes may be bundled into one numbered release. The versioned changelog must name every included fix.
- Finish one release before beginning the next: package it, deploy it, and check the declared live acceptance surfaces. A tag or source commit is not a finished release.
- A declared gap is an incident record, not proof of a package or deployment. It retires the identifier without falsifying release history.

## The two channels

| Channel | Git branch | Tag | Smack Central manifest |
|---|---|---|---|
| BITCHIN' / beta | `dev` | `vX.Y.ZD` | `latest-dev.json` |
| BORING / stable | `master` | `vX.Y.Z` | `latest.json` |

FEDISTRUCTURE uses the same channels:

| Channel | Manifest |
|---|---|
| BITCHIN' / beta | `latest-fedistructure-dev.json` |
| BORING / stable | `latest-fedistructure.json` |

## Rules

1. All ordinary implementation pushes go to `dev` only. They do not receive a
   tag and cannot alter either release manifest.
2. A beta candidate gets the next sequential `D` tag only after the complete
   candidate is ready for Smack Central. Do not tag intermediate commits.
3. Smack Central may package a `D` tag only into the dev manifests.
4. A tag becomes immutable when Smack Central publishes that build. Fixes found
   after publication go back to `dev` and receive the next sequential `D` tag.
   An unbuilt mistaken tag may be corrected or removed before publication.
5. Stable promotion carries the TESTED TREE forward with no code change. The
   stable candidate is exactly one commit above its matching `D` tag, and that
   commit's entire diff is the two version constants plus an added changelog
   section, verified by `tools/_build/stable-candidate-check.php` (SS-1077).
   "The exact commit that was tested" means that tree: the candidate introduces
   no code difference from the commit the `D` tag was tested on. `master` must
   fast-forward to the candidate; no release-only code changes are allowed
   during promotion.
6. Only after promotion is the plain stable tag created and the stable
   manifests published.
7. Never create the plain and `D` tags together at the start of testing.
8. Never push implementation work directly to `master`.
9. **Skin rendering is a compatibility contract.** With unchanged saved settings
   and unchanged content, every skin must render identically to its pre-strip
   reference. Any difference is a regression and must be restored; it is not a
   redesign opportunity, and the changed output must not be described as
   "authoritative." A release that changes any skin render without an explicit,
   reviewed reason in its release-gate evidence fails. Silence is not approval.
10. **A review branch is deleted when it merges**, by whoever merges it, on the
   remote and locally. A merged branch holds nothing its merge does not -- the
   commits are on `dev` -- so only the name is lost, and leaving it is how the
   branch list grows into something the owner has to ask about. Sean, 2026-10-31,
   asked for a tidy-up and said he asks for it constantly; this is so he does
   not have to. Before deleting, confirm the tip is reachable from `dev`
   (`git branch -r --merged Github/dev`). Anything NOT merged is listed with its
   SHA for a decision, never deleted. Never delete `dev`, `main`, `master`,
   `history`, any tag, or a branch still waiting on review.
11. **A merge gets a written subject.** `git merge` without `-m` leaves
   "Merge remote-tracking branch '...'", and `dev` carries both those and
   real ones; the contrast is what reads as careless to a stranger. Say what
   the merge brings in.
12. **Changed features require real-site parity evidence.** Before a release
   gate can be signed, every changed feature must be clicked through on a real
   site against its ticket acceptance text. The parity record names the exact
   commit, checker, site, result, Brain Trust message, and capture references.
   Repository tests do not substitute for this check.

**On `dev`, EVERYTHING carries the `D`** — the source constant
(`SNAPSMACK_VERSION` / `SNAPSMACK_VERSION_SHORT` = `X.Y.ZD`), the changelog
heading, the tag, the package, the manifest. The plain `X.Y.Z` exists only
after promotion to `master` (rule 6). Sean, 2026-09-19: "we are only working on
dev branch right now, EVERYTHING is D." Do not strip the D from the constant
on `dev` for any packaging reason; fix the packager instead. A Git tag alone
does not mean it was packaged or installed. Check the published manifest and package before calling it shipped.
The `tag-dev` helper rejects a skipped or reused number in the same version
series. An unbuilt mistaken tag can be corrected under rule 4; a published tag
must remain at its original commit.

## Development hotfixes

A development hotfix uses the same dev manifest, signed updater and SMACK CENTRAL
Build Dev & Publish action as the regular development release. An updated
updater must be published in a regular base before the first hotfix on that base.
The 1039D updater orders 1039D.1 below 1039D, so the 1040D regular release is
the first intended compatible base.

Sean or the PM records eligibility in Brain Trust with the ticket and the last
known-good behavior. The branch starts at the latest published dev tag. A
hotfix restores a regression or removes a blocker Sean has identified. It
includes the previous fixes on the same base, so updating from the base
directly to the latest hotfix works. The next identifier is one higher than
the latest published hotfix on that base. The annotated tag, both source version
constants and the changelog identify the same version.

The gate note binds the exact candidate and published parent and records the
ticket, eligibility order, independent review, targeted regression and rendered
comparison. The full suite can be reused only if the exact fix delta passed it
on dev. A conflict, manual edit or any delta difference requires a full run.
After publication, verify that dev contains the fix using patch-id or equivalent
evidence before retiring the branch. Keep the regular dev version on dev and
record the hotfix count on its base in the release history.

Rollback (SS-1846) is a separate operation. Development discovery keeps moving
forward using the published version order. A later rollback implementation
must select an explicit signed artifact and verify its installation state. An
older hotfix identifier stays immutable and is never reused to roll back.

Run `tag-hotfix` from a checkout with the current release tooling. Point
`--worktree` to the hotfix checkout, and provide the ticket, review,
eligibility order, rendered evidence and targeted regression test. The
command prepares the local tag and note. The owner pushes the note and tag
together from the tooling checkout, then packages the tag in the dev panel.
After publication and the back-merge, `verify-hotfix-backmerge <version>`
checks that GitHub's dev contains the patch before the release branch is retired.
Before replacing a published hotfix, the publisher atomically saves its live
manifest as a versioned receipt. The next publication stops if that receipt
cannot be saved, so an older hotfix remains verifiable after it is superseded.

## Commands

Use the guarded helper rather than hand-written Git release commands:

```text
php tools/release-flow.php status
php tools/release-flow.php push-dev
php tools/release-flow.php tag-dev 0.7.456
php tools/release-flow.php promote-stable 0.7.456 --yes
php tools/release-flow.php gate-note --security=pass --parity=pass \
  --skin-render-parity=pass --authority=approved \
  --demo-parity-record=C:/evidence/release-demo-parity.json
```

`tag-dev` runs the repository regression checks before pushing. Promotion
refuses a dirty tree, a missing/mismatched `D` tag, a non-fast-forward master,
or an already-used stable tag.

## Development and stable evidence

For a D-build, the independent reviewer writes a note against the exact commit.
Cite the full suite result, the review covering every change, and a demo of
each changed feature from an exact-commit localhost install. Use the latest
prior development tag as the skin baseline. Include one evidence reference
for every changed skin and each changed CSS file outside a skin. With no
skin or CSS changes, leave the evidence options empty.

```text
php tools/release-flow.php gate-note --tier=dev --security=pass --authority=approved \
  --tests=pass --test-reference=ROOM-TEST-MESSAGE --code-review=pass \
  --reviewer=Muse --review-reference=ROOM-REVIEW-MESSAGE \
  --demo-parity-record=C:/evidence/release-demo-parity.json
```

For example, add `--skin-evidence=skins/tilez:tilez-review` if TILEZ changed.
The D-build tag command runs the full suite and checks the signed note. The
pre-push hook selects the tier from the tag suffix and checks it again.

Stable promotion remains Sean's. Use the full gate-note command in the
Commands section to add the full evidence to the existing development note
before promotion. Stable requires the 17-site/102-surface fleet BEFORE,
all packaged skins, browser and demo parity, and separate approval.
Record `skin_render_parity: "pass"` and `skin_render_changes` in the full
note. Document each intentional render difference with its skin, reason and
approved pre-strip reference. A D-build note alone does not qualify.

The JSON supplied with `--demo-parity-record` must have this shape and must
name the exact `HEAD` commit:

```json
{
  "commit": "40-character commit SHA",
  "status": "pass",
  "checked_by": "person who performed the real-site check",
  "checked_at": "2026-11-23T12:00:00-05:00",
  "features": [{
    "ticket": "SS-1508",
    "acceptance": "the ticket acceptance text that was checked",
    "site": "https://real-site.example/checked-page",
    "result": "pass",
    "room_message_id": "Brain Trust result message ID",
    "captures": ["capture-1920.png", "capture-1024.png"]
  }]
}
```

At least one changed feature and one capture per feature are required. The
release note retains the feature summary and a SHA-256 digest of the complete
record, so the tag and pre-push checks fail closed if the proof is absent.

## Smack Central

- During beta, build only from the BITCHIN' panel and select the `D` tag.
- For a FEDISTRUCTURE beta installer, download `releases/fedup.zip`, upload the
  `fedup.php` inside it to the new site, and open `fedup.php?track=dev` there.
  SMACK CENTRAL publishes that ZIP and never a `.php` file in `releases/`.
- After promotion, build from the BORING panel using the plain tag.
- Publishing a Git tag does not update sites. Updating a manifest does.

### Skins that require a new asset handle

Before handing off a core release, check the changes to
`core/manifest-inventory.php`, `assets/ASSET-INVENTORY.json`, and the skin
manifests. If a skin requires a handle added by the release, list each affected
skin in the release notes and say to update Smack Central before packaging them.

Publish the core release, run **Smack Central Update**, then package the listed
skins. The Skin Packager validates handles against Smack Central's installed
inventory. Selecting the new Git ref in the Skin Packager leaves that inventory
at its installed version.

For 0.7.1031D, update Smack Central before packaging AURORA, GAME ON, HEURISTIC,
INSTANT CAMERA, JIVE TURKEY, PARADE, SLIDERS, SUDDEN IMPACT, and THE GRID. Their
manifests require `smack-feed-rollback`, introduced in that core release.

### Skin version numbers

SS-1512, from Sean's rulings of 21 November and 1 December 2026. Rules marked
ENFORCED are refused by the Skin Packager (`smack-central/sc-skins.php`, using
`core/version-series.php`, the one place versions are compared). Rules marked
OWNER PROCESS are not checked by any code; they are kept by the people involved.

- **Under 1.0 while SNAPSMACK is in alpha.** ENFORCED: nothing is published at
  1.0 or above (`snap_version_series_problem`). "Stable" and "beta" are labels,
  never part of a version number.
- **The minor is Sean's maturity score for the skin, 0.1 to 0.9.** OWNER
  PROCESS: only Sean changes it, and the packager does not know who did (it
  accepts 0.8.1 after 0.7.10). A skin reaches 1.0 only when it passes review and
  the demo-parity check and ships through the Gallery, and not while SNAPSMACK
  is in alpha.
- **The patch moves by exactly one per publish.** ENFORCED: with the same epoch
  and the same major.minor as the published entry, the next version is the
  published patch plus one, with the build letter unchanged
  (`snap_skin_publish_step_problem`). 0.7.46 is followed by 0.7.47, never 0.7.48.
  A version that is not newer than the published one is refused too.
- **A version that has been published is never reused.** ENFORCED: a package
  already in the releases folder for that version is refused, and removing it
  is Sean's decision.
- **Re-baselining an old 1.x skin uses the epoch.** A skin that was published at
  1.x before this rule moves to its scored 0.x minor with `version_epoch` set in
  its manifest, so sites that hold the old 1.x number see the new release as
  newer. ENFORCED: the comparison uses the epoch
  (`snap_release_version_with_epoch`). OWNER PROCESS: the re-baseline is one
  skin at a time, never a sweep, and PHOTOGRAM and THE GRID are excluded by
  name.
- **A version bump is a recorded change, and it happens once per publish.**
  Within the same epoch and major.minor, the published version is the last
  published version plus one, exactly, however many changes go into the skin
  before the next publish. The first change to a skin after a publish raises its
  patch by one, in the same commit; later changes before the next publish do not
  raise it again. A change of maturity score or a re-baseline follows the rules
  above instead. ENFORCED: only the plus-one step. OWNER PROCESS: when the bump
  is made, and that the changelog names every change.

## Recovery from an accidental stable push

If the stable manifest was not published, preserve the commit on `dev`, revert
or otherwise restore `master` with a normal history-preserving commit, and
remove the premature stable tag only after confirming the exact target. If the
stable manifest was published, never reuse that version: fix forward through
`dev` and promote the next unused version.

<!-- ===== SNAPSMACK EOF ===== -->
