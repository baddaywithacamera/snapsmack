<!-- SNAPSMACK_EOF_HEADER: Last non-empty line is the canonical SNAPSMACK EOF marker. -->

# 2. Two journeys, start to finish

## A visitor opens a page on snapsmack.ca

LIVE today:

1. The browser asks for the page. DNS sends it to Cloudflare.
2. Cloudflare passes it through the tunnel to the owner's server.
3. Apache sees the name `snapsmack.ca` and picks that site's folder.
4. PHP builds the page. The home page and the skins page also fetch small
   public statistics from a few example sites.

So every page depends on the server being up.

PLANNED: Cloudflare Pages answers most pages itself. A small program there,
`tools/_build/pages/_worker.js`, passes the rest to the server under a second
name. Passed on are `/releases/`, `/smack-central/`, `/api/` and three PHP
endpoints. The full list is `ORIGIN_ROUTES` in
`tools/_build/render-snapsmack-ca-static.php`.

## An installed site looks for an update

SOURCE: `core/updater.php`.

1. The site asks for `latest.json`, or `latest-dev.json` if its owner chose the
   development track. Those addresses are written into the CMS.
2. It compares the version there with its own.
3. When the owner presses update, it downloads the ZIP the list names.
4. It checks the ZIP's SHA-256 checksum, then checks the signature with the
   public key it already holds. Either failing means nothing is installed.
5. It installs the files and runs the database changes that came with them.

The key that matters is the one already on the site. Someone who took over the
web server could change a list, but could not make a package that sites accept
without the private key.

Skins work the same way from `/releases/skins/registry.json`. SOURCE:
`core/skin-registry.php`.

How to tell it is working: on any site, the System Updates page shows a recent
successful check, and the version it names matches the list.

<!-- ===== SNAPSMACK EOF ===== -->
