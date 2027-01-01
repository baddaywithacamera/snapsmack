<!-- SNAPSMACK_EOF_HEADER: Last non-empty line is the canonical SNAPSMACK EOF marker. -->

# 3. Releases: from a commit to a signed package

Facts supplied by Codex, 31 December 2026. `RELEASING.md` is the full procedure.

- **Two tracks.** Stable was 0.7.1053 and development 0.7.1055D on that date.
  LIVE. A development version ends in `D`.
- **Steps.** Work is merged to `dev` and reviewed; the exact commit is tested;
  a tag is made; the owner builds from that tag in SMACK CENTRAL's Release
  Packager, which writes the signed ZIP and then the version list. A package
  can also be signed on a separate offline machine and submitted there. SOURCE:
  `tools/release-flow.php`, `smack-central/sc-release.php`,
  `smack-central/sc-release-signed.php`, `tools/protect-the-package/`.
- **Who.** Agents may prepare and tag. Only the owner publishes, and only the
  owner makes a release stable.
- **A tag is not a release.** Sites follow the version list, nothing else.
- **No version is reused.** Once a tag is on GitHub it does not move.

## Where the keys are kept

| Key | What it does | Where the private half is kept |
|---|---|---|
| Release key | Signs every package | SMACK CENTRAL's server-only settings file, which is never in the repository. Codex confirmed on 31 December 2026 that one is configured there, without reading it. Offline signing exists so it need not be |
| Root key | Signs only an announcement that the release key has changed | The owner's password manager, offline, according to `core/updater.php`. NOT CHECKED |

The public halves are in the source and are meant to be seen.

## Checking a release

Open the version list, then the ZIP it names. Version, checksum and signature
must agree. If a tag exists but the list is old, the build was not published or
it failed: read the packager's result before trying again.

<!-- ===== SNAPSMACK EOF ===== -->
