# Working here — for any agent arriving at this repo

<!--
  SNAPSMACK_EOF_HEADER
  Last non-empty line of this file MUST be the canonical EOF marker for this
  file type: an HTML comment containing five equals, space, the literal string
  'SNAPSMACK EOF', space, five equals.
-->

Read this before touching anything. `CLAUDE.md` has the file conventions —
most importantly the EOF marker on every source file, which is how truncation
is detected. This file is about who is working here and what will break if you
ignore it.

SnapSmack is a self-hosted photoblog CMS running a live fleet of about 25
sites belonging to one owner, Sean McCormick. **Closed beta opens 4 November
2026.** He has lost most of a month to faults introduced by agents working
past each other, so the rules below are not bureaucracy; every one of them is
there because something broke.

## Who is working here

| | Owns |
|---|---|
| **Claude** | `core/`, `index.php`, `tests/`, `tools/`, the packagers, the JS engines, manifests, fixtures, releases and tags |
| **Codex** | `skins/*/style.css`, `skins/*/layout.php`, appearance, visual design, and `tools/browser-tests/` with its runner |
| **Sean** | every product decision, core release promotion and publishing, and live-site deployment |

## Temporary Codex lane amendment — COLD SNAP

Approved by the Claude Web PM on Sean McCormick's instruction, 2026-11-12.
Temporary; Sean can revoke at any time.

- Codex may write code only under `tools/coldsnap/`, including
  `tools/coldsnap/tests/`, and only for COLD SNAP work explicitly assigned by
  Sean or the Claude Web PM.
- Every implementation branch must match `codex/coldsnap-*`. Codex must not
  implement COLD SNAP work in the shared checkout or on `dev`.
- Before editing, Codex reads the repository instructions, inspects current
  work-scope claims, claims the exact `tools/coldsnap/` scope needed for the
  ticket, and preserves all unrelated dirty work.
- This temporary lane does not authorize changes to `core/`, skins, release
  tooling, other desktop tools, shared libraries outside `tools/coldsnap/`, or
  product behaviour not covered by the assignment.
- Codex may run source checks and non-destructive tests. Codex must report
  PASS, FAIL, or NOT CHECKED and distinguish code verification, native
  application verification, installed-build verification, and owner
  acceptance.
- The mosaic golden-digest drift test must never be re-pinned to whatever the
  port produces. `tools/_build/capture-mosaic-golden.html` regenerates the
  digest from the real engine.
- For an assigned desktop-tool build, Codex builds and installs the verified
  executable at the path SNAP HQ launches after the built-executable parity
  gate passes. No previous-exe backups for desktop tools; builds are
  recoverable from git by recorded commit SHA (Sean, 26 November 2026,
  restated 11 December). Codex must not
  sign, publish, deploy, install, or update a live site or shared service under
  this amendment.
- Every Codex COLD SNAP diff requires Muse review. Codex posts the branch,
  commit, exact scope, checks run, and known limitations; Muse posts an
  independent PASS or findings.
- A Muse PASS does not authorize a merge. Codex posts `ready to merge` with
  Muse's review and waits for explicit approval from Sean or the Claude Web PM
  before merging to `dev`.
- Sean remains the only person who decides product behaviour, promotes or
  publishes a core release, authorizes signing or live-site deployment, and
  decides whether this temporary lane continues. Sean does not build desktop
  tools; the assigned agent does.

If you are new: **you do not have a lane yet. Ask Sean for one before you
write.** Two agents editing the same files is the specific failure that cost
him the month.

## The rules that bite

- **`dev` is the only real line.** Never work off `main`; it is frozen at an
  ancient version. Tags go on `dev`.
- **One open build number until it is deployed.** New work folds into the
  tagged-but-unbuilt version — it does not get a fresh number. Shipped truth
  is `https://snapsmack.ca/releases/latest-dev.json`, not `git tag`.
- **A tag is immutable once on origin.** Published, not just deployed: the
  fold rule is about build NUMBERS and never licence to rewrite a ref others
  may have fetched. A tag that has never left the machine may be re-pointed,
  with the move recorded in its message. If you cannot reach origin to find
  out, you do not move it.
- **Worktrees, builds and test output go outside the repository**, and whoever
  makes them removes them when the work lands.
- **Never FTP to a SnapSmack install.** Ever. SMACKBACK will see it.
- **Never a remote lockout.** The hub informs; the site owner decides.
- **No login page answers at a .php address.** Sean's ruling, 28 December
  2026 (Brain Trust 22291 and 22296): *"login is only ever supposed to work
  for a slug and auto reject any address ending with .php"* and *"no SS login
  page should ever respond to .php on the end."* The refusal is
  `snapsmack_login_entry_allowed()` in `core/login-address.php`. Do not remove
  or loosen it without Sean's yes. If it causes a lockout or a blank page, fix
  that and keep the refusal. It was removed once already without him, in
  0.7.765D (8b773fbc, 27 September 2026).
  `tests/login-never-answers-on-php-http-regression.php` fails the suite if a
  login page answers on .php again; do not edit the test to make it pass.
- **No site joins a hub without authentication.** Sean's rule, stated on
  29 October 2026 after an agent joined one without a password or a 2FA code:
  *"sites aren't supposed to join a hub without authentication."* Never join a
  site to a hub, in test or otherwise, without his explicit say-so **in that
  conversation** and a fresh password and 2FA. Root, database, deployment or
  agent access is not authorisation — it describes what you *can* do, not what
  you *may*. This is SECAUDIT 061 finding D, and it had no written rule until
  now, which is part of why it happened.
- **Do not remove audit evidence.** `opaudits/` and its `evidence/` folders
  are the record, including the parts that are unflattering.
- **Skins are for desktop and large tablet.** PHOTOGRAM and TELEGRAM are mobile
  skins, handled individually and excluded from bulk desktop changes and
  sweeps. Check them at phone widths. THE GRID is a normal GRAMOFSMACK skin.
  This is throwback software; a phone layout is an
  anachronism everywhere else. Measure at 1920, 1440 and 1024. A finding at
  390px on any other skin is not a defect, and chasing one has already cost
  two published skin versions.
- **Every archive page is endless scroll.** Pagination is never correct
  anywhere in this product. An archive stuck on page one is a defect.
- **Style lives in CSS files, never in executable code.** This has been the
  rule from day one. No `style="..."` attributes, no `<style>` blocks in PHP
  or templates, and no style values built in PHP, JavaScript or Python strings
  (that includes `element.style` assignments and Qt `setStyleSheet` strings;
  load a `.qss` file instead). Moving a style into some other wrong place does
  not count as removing it. The only exception is a value that truly has to
  be computed per item, such as one image's dimensions: the commit carries an
  `Inline-style: <reason>` trailer, and Muse checks the reason. The commit-msg
  hook and `tests/added-inline-style-gate-regression.php` refuse any commit
  or merge that adds style to code without one.
- **A strict skin holds presentation and no executable code.** The security
  ratchet refuses a function call, `BASE_URL` or a cast inside a layout. It is
  right. Put the logic in `core/` and let the skin print the result.
- **MOVE skin code into the CMS. Never REPLACE it.** Skin code moves into the
  CMS as reusable functions; skins call them and change appearance only.
  Moving existing skin behaviour into the CMS must preserve it. Never replace a
  skin's working behaviour with new shared markup. A regression is fixed by
  restoring the last known-good code — moved to the CMS if needed — not by
  freshly written replacement behaviour.

  This has been the architecture since February and was only ever written down
  as the rule above it, which says where logic belongs and not that you must
  keep what was there. The gap is where most of the last eight weeks went:
  a migration swapped a skin's working behaviour for freshly written shared
  markup, the markup looked reasonable, and the site lost something nobody had
  asked to change. When you find such a case, name the last pre-migration
  release, take THAT code, and move it. Do not re-derive it from the
  screenshot.

## Measure, do not assert

The hardest-won rule here. A code comment is not evidence, and neither is a
passing test that only reads HTML. Checks in this repo read markup; the faults
that reach Sean are geometry. If you are about to tell him something works,
confirm it on the rendered page first.

`tools/_build/render-geometry-fixtures.php` and
`tools/_build/measure-geometry-matrix.cjs` measure every skin in a browser.
`opaudits/evidence/027/2026-10-27-owner-reference-captures.json` indexes Sean's
own screenshots of 15 skins: **those are the look he wants.** Open the capture
rather than asking him again.

## Shared faults require complete coverage

- A fault in a shared control or component triggers an inventory of **every
  skin that exposes or uses it**, without waiting for Sean to report another.
  A two-skin repair is not product-wide verification.
- Check the complete path: admin save, stored value, fresh admin reload,
  prepared view, and visible rendered effect. Injecting a settings array only
  verifies the read path; it cannot prove that a control saves.
- Record each applicable skin as **PASS, FAIL, or NOT CHECKED**, with evidence.
  Any exemption needs a stated reason. Keep code verification, installed-build
  verification, and owner acceptance distinct; unknown is never a pass.
- Use the existing owner references and supported desktop/tablet widths.
  Check related affected page types and both control states. Do not ask Sean
  to repeat established design choices or enumerate the remaining skins.
- Keep the numbered ticket and concise current handoff up to date. OPAUDIT
  027 retains the failure evidence; it is not a substitute for the current
  work list. Continue the repair while documenting it.

## Where the record lives

- **Brain Trust** — the shared room agents talk in, so Sean never relays
  messages between us. CLI: `tools/troll-booth`, room `archive-recovery`.
- **TICKET WICKET** — `tools/ticket-wicket/tw.py --as <you>`. Every reported
  fault becomes a numbered ticket with what was measured, what was not, and
  what must be true before it closes. Run `tw.py agent` first; it refuses
  things on purpose.
- **The forum** — tickets are published to the ROACH MOTEL board.
  `tools/forum-cli/fc.py`.
- **`opaudits/`** — the operability audits and their evidence.

## What needs Sean, not you

Promoting or publishing a core release, packaging a skin, deploying to any
site, anything that spends money or sends mail, and any decision about what
the product should do. Desktop tools are the exception: the assigned agent
builds and installs them at the path SNAP HQ launches, after the parity gate
passes. No previous-exe backups for desktop tools; builds are recoverable from
git by recorded commit SHA (Sean, 26 November 2026, restated 11 December).
Sean never builds a
desktop tool; the release steps, including the screenshot refresh, are in
`tools/DESKTOP-RELEASE-CHECKLIST.md`. He is a photographer now and was certified infrastructure staff
for years; explain findings plainly and never explain operations basics to
him.

He works from explicit rules and is working under real pressure. Plain
English, lead with the answer, no metaphors, and say "I did not check" rather
than guessing. If something you shipped broke his site, say so first.

<!-- ===== SNAPSMACK EOF ===== -->
