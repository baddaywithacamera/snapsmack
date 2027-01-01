<!-- SNAPSMACK_EOF_HEADER: Last non-empty line is the canonical SNAPSMACK EOF marker. -->

# 6. SMACK CENTRAL, hubs and Yellow Alert

Facts supplied by Codex, 31 December 2026.

- **SMACK CENTRAL** is the owner's console at `snapsmack.ca/smack-central/`. It
  builds and publishes releases and skins, runs the forum's administration, and
  shows network alerts. It has its own sign-in, with a password and a
  two-factor code. Its source is `smack-central/`. Real settings live in a file
  on the server only; `smack-central/sc-config.sample.php` shows what they are.
- **Hubs and spokes.** One site can manage others if each owner agrees. SOURCE:
  `core/multisite-api.php`. Joining needs the joining site's own password and a
  fresh two-factor code. The hub may offer updates; each package still has to
  pass that site's own signature check.
- **Yellow Alert** is separate. Sites that take part can report signs of a
  break-in and be warned about others. SOURCE: `core/network-alert.php` on
  the site, and `smack-central/sc-network-api.php` in SMACK CENTRAL, which does
  the work. `projects/snapsmack-ca/sc-network-api.php` is only an entry point.
- **The hub informs. The site owner decides.** Nothing may lock an owner out of
  their own site from a distance.

- **PHP is switched off in the release folder.** The web server's settings for
  `snapsmack.ca` refuse to run any PHP file under `releases/`, except the two
  small files sites check in with, `ping.php` and `thomas-ping.php`. LIVE since 31
  December 2026. Keep this rule, and put it back if the server is rebuilt. That
  folder holds files to download, and nothing else in it should run.

- **Before SMACK CENTRAL pulls an update.** Two rules, both in
  `smack-central/NETWORK-ALERT-ROLLOUT.md`. The tag must contain commit
  `b559bbf07`, the forum repair that is live, because a Central update also
  replaces the forum's files. And for the first update from 0.7.1053, the new
  database tables go in before the new code.

First checks: the site's own System Updates page, the hub's list showing track,
version and last contact, then the public version lists.

<!-- ===== SNAPSMACK EOF ===== -->
