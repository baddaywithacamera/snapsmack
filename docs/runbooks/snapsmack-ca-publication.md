<!-- SNAPSMACK_EOF_HEADER: Last non-empty line is the canonical SNAPSMACK EOF marker. -->

# Publishing snapsmack.ca and updating SMACK CENTRAL

## Public site publication

Publish public pages and assets separately from Central Pull. The source is the approved commit on GitHub `dev`, under `projects/snapsmack-ca/`.

1. Fetch the approved commit into a clean checkout. List the specific paths and compare each live file with the last published version before writing. If live contains an edit absent from GitHub, bring that edit into the reviewed change before publishing.
2. Use an owner-authorized PROX VOX session to publish only the approved files to the matching paths under the site document root. Record the live checksums and keep the prior copies outside the web root. Require the expected live checksum for each replacement. An asset or report can be published before the page that links to it. Deletions need an explicit decision.
3. Verify the committed source against the live source and check the public URLs, including the rendered change where applicable. If the cache still serves an old asset, refresh only its URL and verify again. To revert a publication, publish the reviewed earlier files from GitHub with the same checks.

This workflow covers the public pages, their shared includes, images, styles, audit reports and other tracked site assets. Exclude the three service files listed below, repository metadata, local configuration, session data, generated releases and registries, and other runtime files.

## Central Pull

Central Pull continues to update the `smack-central/` application, its dependencies and the forum API. The only files it copies from the public site directory are:

- `sc-network-api.php`, the web-root endpoint used by installed sites for Network Alert.
- `sc-subscribe-redirect.php`, the compatibility entry point to the same Central handler.
- `install-manifest.php`, the installer endpoint that reads the published skin registry.

The selective fetch and the web-root copy use the same three paths. The copy uses that list even when the fetch falls back to the complete release ZIP. The Pull log names each of the three writes and any file it could not install.

## First delivery of the split

The existing updater runs the first Pull. It would still copy public pages from the tag even if that tag included the fix. Use a separately approved two-file bootstrap before running the first Pull.

1. Confirm that the exact tag shown on the Update page contains both reviewed files with their expected checksums. The new updater's first Pull must target a tag containing the split, since a Pull can replace the updater itself. Do not Pull an older tag across this transition.
2. With explicit owner authorization for direct Central deployment, record the live checksums and preserve both files outside the web root. Put Central Pull on hold while installing and checking the pair.
3. Through authorized host access, apply the reviewed `smack-central/sc-update-fetch.php` first, then `smack-central/sc-update.php`. Use the expected live checksum on each replacement, preserve the deployed owner and mode, and read back and lint both files. Load the authenticated Update page with a normal GET and confirm the intended tag. Stop if any check fails. If rolling back the pair, restore `sc-update.php` first and the fetch helper second while Pull stays on hold.
4. The owner authorizes and runs the first Pull. Verify the recorded Central version, the three named web-root writes, a read-only Network Alert status response and an installer manifest response. Check before-and-after checksums of a changed public page and shared include. Verify the forum still loads. A mismatch stops the rollout for investigation.

<!-- ===== SNAPSMACK EOF ===== -->
