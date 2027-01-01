<!-- SNAPSMACK_EOF_HEADER: Last non-empty line is the canonical SNAPSMACK EOF marker. -->

# 4. Skins

Written by Claude Code from the source, 1 January 2027.

## What a skin is

- A skin is a folder under `skins/`. It holds a manifest (`manifest.json`), a
  layout (`layout.php`) and a stylesheet (`style.css`). SOURCE.
- **Skins hold appearance. Behaviour lives in `core/`.** A skin may not read the
  database, decide who can see something, or bring its own JavaScript. The rule
  and its reasons are in `docs/skin-architecture-contract.md`.
- Most skins are for desktop and large tablets. PHOTOGRAM and TELEGRAM are the
  two made for phones.
- The manifest gives the skin's version, its status (`stable`, `beta` or
  `development`) and the oldest CMS version it works with. On 1 January 2027 the
  source held 32 skins: 25 stable, 3 beta and 4 in development. SOURCE.

## How a skin reaches a site

Skins do not ship inside the CMS package.

1. The owner builds the skin in SMACK CENTRAL's Skin Packager
   (`smack-central/sc-skins.php`). It makes a signed ZIP and updates the skin list.
2. Sites read that list, `https://snapsmack.ca/releases/skins/registry.json`. It
   named 31 skins on 1 January 2027. LIVE.
3. A site checks the signature before it installs a skin, as it does for the CMS.

So merging a change to a skin does not change any site. Nothing happens until the
skin is packaged and the site's owner installs it.

## Version numbers

`RELEASING.md` has the full rule. Each publication raises the last number by one.
The owner sets the middle number, as a score of how finished the skin is.

## Separate lists for stable and development

PLANNED. New lists at `releases/skins/tracks/registry.json` and
`releases/skins/tracks/registry-dev.json` will let a site on the stable track see
only stable skins. The stable one answered 404 on 1 January 2027, as expected.

- The old list keeps its address and its format, because older sites read it. Skins
  are still added to it and updated in it.
- The new stable list must be published, with every stable skin in it, before any
  CMS release that reads it. Otherwise those sites are offered no skins.
- A site whose owner set their own skin list keeps using that one.

## If something is wrong

- **A site is offered no skins, or an old version:** open the list above. If it
  does not name the new version, the skin was not published. If it does, read the
  message on the site's own skin page.
- **A skin looks wrong after an update:** compare it with the last version that was
  right, and bring that code back. Do not rewrite it from a picture.

<!-- ===== SNAPSMACK EOF ===== -->
