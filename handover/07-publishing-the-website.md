<!-- SNAPSMACK_EOF_HEADER: Last non-empty line is the canonical SNAPSMACK EOF marker. -->

# 7. Changing snapsmack.ca

The website's source is `projects/snapsmack-ca/`. It is published separately
from the CMS and from SMACK CENTRAL.

LIVE today:

1. Change the page in GitHub's `dev`, and in the owner's working copy, so both
   hold the same file.
2. An agent uploads that file through PROX VOX, a tool in `tools/proxvox/` that
   reaches the server only while the owner has a session open. It checks what
   is on the server first and reads the file back afterwards.
3. Open the public page and look at it.

The full procedure is `docs/runbooks/snapsmack-ca-publication.md`.

To see where GitHub and the live site differ:

```
php tools/_build/render-snapsmack-ca-static.php build-folder
php tools/_build/compare-snapsmack-ca-live.php build-folder
```

The first builds the whole site into a folder. The second compares that folder
with the live pages and lists any that differ or are missing. It is run by hand.

PLANNED: a change merged to `dev` is built and published by GitHub to
Cloudflare Pages. The workflow is `.github/workflows/snapsmack-ca-pages.yml`.
Its publishing step is switched off, and GitHub Actions is off for the
repository. Once it is on, the repository is the only source and nothing is
uploaded by hand.

<!-- ===== SNAPSMACK EOF ===== -->
