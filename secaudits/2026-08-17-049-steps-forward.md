<!--
  SNAPSMACK_EOF_HEADER
  Last non-empty line must be the canonical SNAPSMACK EOF HTML comment.
-->

# SECAUDIT 049 - Steps Forward: what was decided, what was done, what is still open

| Field | Value |
|---|---|
| Audit ID | 2026-08-17-049 (closing record) |
| Audit date | Audit 2026-08-17. This closing record 2026-12-25, checked against `dev` at `7c77ffa69`. |
| Component | Public error pages, image decoding, branding SVG, upload folder guards, include-file guards, community sign-in tokens, security headers, and the release track |
| Read point | The 049 audit at 0.7.533D, and this file's own draft (v0.2, 2026-08-17), which it replaces |
| Status | CLOSED as an audit. Most findings are fixed and shipped. The items still open are listed in section 4, each with its ticket or with "no ticket". |
| Reporter | Claude Code wrote the audit and the draft in August, and this closing record in December |

## 1. What this file was

On 17 August 2026 this file was a draft called "Steps Forward". It listed what SECAUDIT 049 found, proposed a fix for each, and said "Awaiting Codex and Sean". It stayed a draft for four months. Nobody came back to say which steps were done. This record does that, from the code, the git history, the CHANGELOG and the tickets.

The other three 049 files are unchanged: the audit itself (`2026-08-17-049-cms-compliance-and-image-handling.md`, published as a PDF on the security page since August), the compliance standard, and the post-model inventory.

## 2. The four facts the draft asked Sean for

1. **Is the whole fleet on the development track?** Yes. Sean confirmed it on 17 August, and the audit file was corrected the same day. The "frozen stable track" finding fell to a process risk.
2. **Did the live header check after 0.7.529D pass?** No. The 17 August sweep found 17 of 26 sites sending neither HSTS nor CSP. See item A10 below.
3. **Is every site on Apache 2.4 without the old access module?** No record answers this. It no longer matters for the upload guards: since 0.7.538D they use the modern rule with a fallback for the old one.
4. **How easy is it to get a write-scoped token for the Pixelfed API?** No record answers this. It matters less now: since 0.7.1016D every upload through that API is checked for size before it is decoded (item 3).

## 3. Item by item

**1. Stable track frozen.** Decided: no bridge build, because no site was on the stable track. The draft also assumed the project would stop publishing a stable track. That did not last: a stable track is published again (for example 0.7.1047, released 18 December 2026, and the Update Track control in 0.7.1041D, SS-1702). The record I read does not say when or by whom that was decided. The audit's rule still applies to it: a stable site must not run without a security fix while its updater says it is up to date. Ticket SS-1414 records exactly that gap for one security fix: on 14 December the stable release, 0.7.975, did not have it, and the ticket said it would reach stable with 0.7.1041. Which sites are on which track today: NOT CHECKED.

**2. Public pages showed raw errors to visitors. FIXED.** The seven public pages turned error display off and stopped printing the raw error message. 0.7.538D, commit `242642f38`. A fleet check on 26 September found no site leaking error details (recorded on the security page). Test: `public-error-disclosure-regression`, PASS on 2026-12-25.

**3. No size limit before an image is decoded. FIXED on 5 December, three and a half months after we said it was.** On 18 August, 0.7.538D shipped a 4K size check (`snapsmack_local_image_within_4k()` in `core/image-upload-policy.php`), but nothing called it. The commit said so: it "ships but is NOT yet wired to an upload path". On 21 August the 049 summary on our public security page said "local images have a pre-decode 4K ceiling". That was not true on `dev`; it is still true today that nothing calls that function. The real limit arrived on 5 December: Sean set it at 4,000 pixels on the long side and 16 megapixels in all ("the maximum MP we'll take for now", quoted in `core/image-limits.php`). Every upload route, the Pixelfed and SMACKPRESS uploads included, now checks the file's content and its size before storing or decoding it, and the thumbnail and colour tools refuse anything larger. SS-1151, commit `779709ead`, 0.7.1016D. Test: `image-admit-before-store-regression`, 61 checks, PASS. Still open: one admin-only maintenance page decodes stored photographs without the size check; files uploaded since 0.7.1016D have already passed it, older ones have not. No ticket.

**4. SVG logo and favicon stored as uploaded. FIXED.** Decided by Sean: allow SVG, but only after cleaning it. 0.7.538D, commit `d0e26be82`, and from 0.7.1016D the same check runs through `snapsmack_branding_admit()`. Tests: `image-upload-policy-regression`, `image-admit-before-store-regression`, PASS.

**5. Upload folder guards uneven, one using an old rule. FIXED.** One shared guard, using the modern rule, now covers `img_uploads/`, `media_assets/` and `assets/img/`, and is written by the installer, Maintenance repair, recovery and the image upload. 0.7.538D, commit `d0e26be82`. Test: `upload-execution-guard-regression`, PASS. These are web server rules, so they do nothing on a server that ignores them; that limit has not changed.

**6. Include files rely on the web server's block list. PARTLY FIXED.** The five most sensitive files (`updater.php`, `release-pubkey.php`, `skin-registry.php`, `manifest-inventory.php`, `auth-smack.php`) now refuse a direct web request on any server. That fix was first announced as released in 0.7.544 while it sat on an unmerged branch, and actually shipped in 0.7.759D (SECAUDIT 050-B, CHANGELOG 0.7.759D). Test: `direct-access-guard-regression`, PASS. The draft said the rest needed a careful file-by-file pass "or defer". It was deferred. I did not go through the other include files one by one: NOT CHECKED. No ticket.

**7. Community sign-in tokens stored in plain text. FIXED.** Community session, email-verification and password-reset tokens are stored as SHA-256 hashes. The same change fixed sign-in, verification and reset, which had been broken by a column that was too short and a column that did not exist. 0.7.759D, commit `92605713e`. Test: `community-token-hash-regression`, PASS. Fleet keys stay plain text by design; they are sent to other sites.

**The `img_uploads/` old-syntax guard the draft said "ships regardless". FIXED** in 0.7.538D with item 5.

**A10. Security headers (HSTS and CSP) missing on most sites. FIXED on the CMS sites as measured in November; one public site still open; login pages not re-checked live.**
- 17 August: 17 of 26 sites sent neither header.
- 26 September: 12 of 28 sites were still missing them, and the result changed from one check to the next, because only the CMS's PHP sent them and that step was skipped on some responses. From 0.7.759D the web server rules sent both headers as well (commit `63b3c001b`).
- 29 September: the web server CSP line was removed again; the web server still sends HSTS, and CSP comes from PHP only. 0.7.773D, commit `e21e15cc4`. The commit message does not say why. Our security page still says, from its 26 September update, that the web server sends both. Since 0.7.773D it sends only HSTS.
- 9 to 11 November: ticket SS-1274 records Muse's check of 17 CMS sites, all sending both headers, and ticket SS-1291 records all 28 CMS sites' homepages sending both. Those checks covered homepages, not every page.
- 10 November: Codex measured 15 of 30 login pages sending no CSP. The login page never loaded the header code. Fixed in 0.7.992D, commit `8fd270fa7`. Test: `secaudit-049-login-emits-csp`, PASS. The commit said the item stays open until another agent measures login pages live. I found no record of that measurement: NOT CHECKED.
- snapsmack.ca, the project site, sends neither header. That site is not a CMS install. Open: SS-1274.

**The independent review by Codex.** The draft asked Codex to review the two corrected 049 files. I found no record of that review in git or the ticket store. Codex's fleet header sweep of 10 November is the only Codex work on 049 I could find.

**The post model (the 049 inventory file).** On 26 September the publishing paths that made photographs without posts were closed (0.7.759D), and five sites still needed converting. I found no later record of those five sites: NOT CHECKED. No ticket found.

## 4. Still open

| Item | State | Ticket |
|---|---|---|
| snapsmack.ca sends no HSTS or CSP | Open | SS-1274 |
| Login page CSP measured live after 0.7.992D | NOT CHECKED | none |
| Security page says the web server sends CSP; since 0.7.773D it does not | Wrong text on snapsmack.ca | none |
| One admin-only maintenance page decodes older stored files without the size check | Open | none |
| `snapsmack_local_image_within_4k()` still has no caller | Dead code | none |
| Direct-request guards for include files beyond the five | Deferred, not inventoried | none |
| Five sites not yet converted to the post model (as of 26 September) | NOT CHECKED since | none |
| Which fleet sites are on the stable track | NOT CHECKED | none |

## 5. Limits

- Nothing here was measured on a live site for this record. Every "fixed" above comes from the code on `dev` and the tests run on 2026-12-25; every live result comes from the dated record it names.
- I did not search the Brain Trust room. A decision recorded only there is not reflected here.

<!-- ===== SNAPSMACK EOF ===== -->
