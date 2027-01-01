<!-- SNAPSMACK_EOF_HEADER: preserve final EOF marker. -->

# OH SNAP 0.3.11

- Describe a private effect with your configured AI, preview it locally, and keep it on this computer (SS-2215).
- Private effects stay separate from skin projects and exports. Installing on a site and sending an effect for review are unavailable in this build.

# OH SNAP 0.3.10

- Skin exports keep the reviewed CMS engines selected in OH SNAP, including mosaics and the inline photo lightbox (SS-2215).
- Connected BEATBOX previews can read its registered number styles.

# OH SNAP 0.3.9

- AI Assist is a conversation. Ask it a question and it answers in words; ask for a change and it tells you what it will look like first. It remembers what you said before (SS-2027).
- The panel says which AI and model are answering, whether a key is saved, and what can be done on the skin you have open.
- The AI can change exactly what it could before. You still see and approve every change, and it can't send anything to your site.

# OH SNAP 0.3.8

- The preview draws again when you connect to a site. Since 26 October it had refused the styles of nearly every skin and stayed blank (SS-2026).
- If a site's preview can't be drawn, it says why, and no longer leaves the previous site's preview on screen.
- It shows the skin's styles on a sample page, not the site's own pages.
- Saved projects and drafts for a connected site open again.
- New installs use Gemini 4 Hydrogen. If you have saved Settings before, your own model stays until you change it.

# OH SNAP 0.3.7

- Help (F1) has its own place in the toolbar. It used to float over the top right corner, covering the end of Push Variable Overrides and all of the Settings button (SS-2025).
- The window title shows the right version; 0.3.6 still said 0.3.5.

# OH SNAP 0.3.6

- Rebuilt from current dev source with no behaviour change, so SNAP HQ can name the installed build by its commit (SS-1891). The previous build was installed without a record.

# OH SNAP 0.3.5

- Fill the full window width and grow the Saved Profiles list vertically when the window is resized or maximized.
- Uppercase SNAPSMACK in the Site URL and API Key field hints (SPL 2.5 footer already updated on dev).

# OH SNAP 0.3.4

- Match the SNAP HQ desktop suite: black-and-lime controls in place of gold, a desktop-width start screen split into Start designing and Connect to a site panels, and the SNAP HQ launcher icon for the window and executable (SS-1764).

# OH SNAP 0.3.3

- Identify the current SNAP HQ rebuild as 0.3.3 in the window title and exported package notes.

# OH SNAP 0.3.2 — October 26, 2026

- Source CLI creates, edits, validates, renders and exports offline projects through the actual editor services. No paid AI fallback.
- Native executable accepts --cli for capability discovery, project inspection and reviewed package validation/export, with --result JSON output for windowed builds.
- Existing 0.3.1 executable remains separate.

# OH SNAP 0.3.1 — October 26, 2026

- Normal project choices are SMACKONEOUT, the shared GRAMOFSMACK / SMACKTHEMUP skin family, and SMACKTALK.
- GRAMOFSMACK packages declare both `carousel` and `smackthemup` compatibility. Connected SMACKTHEMUP skins use that same family.
- FEDISTRUCTURE is retained internally for older projects but removed from the normal new-project selector.

# OH SNAP 0.3.0 — October 25, 2026

- Build new schema-v2 skins from a fixed presentation-only template checked by the current CMS policy. Export the manifest, template, CSS and review notes through the normal signing/distribution workflow.
- Preview post, archive, landing and static-page layouts using snapshots rendered from that actual template. Safe Unicode fixtures, phone/tablet/desktop widths and preview navigation.
- AI sees the current CSS, starter markup and recent accepted conversation. Provider model IDs are configurable; Gemini no longer targets the retired 2.0 model. Clear timeout, invalid-output and unsupported-feature errors.
- Restore custom CSS and the selected history position when reopening projects. Save one-second recovery drafts and resume the latest draft from the start screen.
- Native project dialogs and awaited confirmations; cancelling a proposal or variable push does not apply it.
- Full CSS/image/layout design, with deterministic variable/range/asset validation. Additional JavaScript engines require separately reviewed template hooks; this build does not invent those hooks or accept generated server code.
- Skin folder, author and version controls. Connected-skin work remains a CSS study; export CSS and check the actual site before applying it.
- Release-build trait import repaired; version 0.3.0 is separate from older installed copies.

<!-- ===== SNAPSMACK EOF ===== -->
