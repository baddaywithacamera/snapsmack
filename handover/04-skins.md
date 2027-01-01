<!-- SNAPSMACK_EOF_HEADER: Last non-empty line is the canonical SNAPSMACK EOF marker. -->

# 4. Skins

OUTLINE ONLY. This section is Gemini's to write and has not arrived.

What is known already:

- Each skin is a folder under `skins/` with a manifest, a layout and a
  stylesheet. Skins hold appearance; behaviour lives in `core/`. SOURCE:
  `docs/skin-architecture-contract.md`.
- Skins do not ship inside the CMS package. Each is a signed ZIP named by
  `https://snapsmack.ca/releases/skins/registry.json`, which listed 31 skins on
  31 December 2026. LIVE.
- PLANNED: separate stable and development lists at
  `releases/skins/tracks/registry.json` and
  `releases/skins/tracks/registry-dev.json`. Both answered 404 that day, as
  expected. The existing list stays exactly as it is, because older sites read it.

<!-- ===== SNAPSMACK EOF ===== -->
