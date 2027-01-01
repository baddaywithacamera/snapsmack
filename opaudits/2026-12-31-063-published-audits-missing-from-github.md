<!-- SNAPSMACK_EOF_HEADER: Last non-empty line must be the canonical SNAPSMACK EOF marker. -->

# OPAUDIT 063 — Published security audits were missing from GitHub and the site source

**AI authorship.** Claude Code, an AI agent, wrote this report from the comparison it ran and the room's records. Codex made the sync. Muse reviewed it.

## What happened

On 31 December 2026 the public security register on snapsmack.ca listed SECAUDIT 080, 080A, 080B, 080C, 081 and 082. The owner's local copy of the site, which is the source it is published from, and GitHub did not match it. The 081 and 082 audits, and the register page that lists them, were on the live site only. The four 080 write-ups were on the live site and on one unmerged branch, but not in the main line, whose register still said the next number was 080.

The next published change made from the owner's copy or from GitHub would have dropped those entries from the live page. That is how the FAQ pages were lost on 28 December (OPAUDIT 061). Nothing was lost this time: the live pages were right, and the copies behind them were behind.

## How it was found

While planning to serve the unchanging pages from Cloudflare Pages, Claude Code built the site from GitHub for the first time and compared every page with the live site. 27 of 33 pages were identical. The security register (buzzers.php) had two audits more on live. Checking the security folder and its register then turned up the four missing 080 write-ups.

## What was done

- Codex copied the live register page and the 081 and 082 audit PDFs into the owner's local copy and onto GitHub, byte for byte (e774ccc69), after backing up the owner's earlier local copy.
- Claude Code added the four 080 write-ups and the missing register rows to GitHub (143fb7348). They are as published, with the one reviewed wording change the project manager ordered for 080C, which the live page already carried.
- Two audit drafts still waiting for their fixes to ship were renumbered from 081 and 082 to 083 and 084, and the register now shows those two numbers as reserved. The next unassigned number is 085.

## What stops it happening again

A comparison script now builds the site from GitHub, fetches every page from the live site, and lists any page that differs and any page on the live site's sitemap that the build does not have. It is written to run automatically on GitHub whenever the site's files, the build or the comparison change on the main development line. GitHub Actions, which would run it, is switched off for this repository, so until the owner decides whether to switch it on, an agent runs the same script by hand whenever site files change and posts the result. Cloudflare's email masking is undone before comparing, so a changed contact address still shows. The comparison only reports: a difference is a question for a person (is GitHub behind, or is live?). It does not block anything or change either copy. Its first hand runs found one real difference, a fix that was on GitHub but not yet uploaded.

The publishing rule from 30 December stands: a change published to the site is committed and pushed in the same job.

## What this does not cover

- Until GitHub Actions is switched on, the comparison runs only when an agent runs it.
- Changes on other branches are not compared until they reach the main development line.
- A file on the server that no page links to and the sitemap does not list would not show.
- It does not check other SNAPSMACK sites.
- We did not establish exactly when or by whom the 081 and 082 audits were uploaded without being committed. The fix does not depend on knowing.

<!-- ===== SNAPSMACK EOF ===== -->
