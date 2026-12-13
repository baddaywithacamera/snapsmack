<!-- SNAPSMACK_EOF_HEADER: Last non-empty line must be the canonical SNAPSMACK EOF marker. -->

# OPAUDIT 051 · The sticky header switch pinned whole profile blocks on the newer skins

**AI authorship:** Claude Code drafted this report. Codex prepared this edition.

**Verification status:** The repair shipped in 0.7.1039D. Two home pages were checked live. Other sites and page types are unchecked.

On December 11 at 22:31 MT, Sean found the header of allinthewrist.photoblogs.fyi turned into a see-through block pinned over his photos: "WHAT THE FUCK HAPPENED TO THE DROPDOWN HEADER????" A minute later, about fauxlaroid.fyi: "IT IS EVERYWHERE. GRAMOFSMACK." "IT WAS NOT THAT FAT BEFORE. IT WAS JUST BIGGER THAN THE SITE AVATAR." "I DID NOT AUTHORIZE THE CHANGE."

## What happened

Commit `33c19c868` (December 4, SS-1028) was written by Claude Code. It made the Sticky Header switch in Global Vibe reach the newer ("strict") skins. Before it, those skins never received the sticky header code at all.

The shared sticky header code pins the first element marked for it, or with the id `header`, or any `<header>`. On the newer skins that was whatever the skin draws as a header. On PARADE and INSTANT CAMERA, two of the GRAMOFSMACK skins, it is the whole profile block: avatar, site name, post count and bio. Measured on the live sites after scrolling:

- allinthewrist.photoblogs.fyi (PARADE): the profile block pinned, 171 px tall, 12% black with a 14 px blur. The photos showed through it and its text was unreadable.
- fauxlaroid.fyi (INSTANT CAMERA): the profile block pinned, 213 px tall, fully transparent.

## What was asked for, and what was built

SS-1028 was about CHAPLIN only. Its acceptance was: with the switch off, CHAPLIN's header scrolls with the page; with it on, the header is fixed and uses the transparency and blur the owner set. Sean never asked for the switch to reach any other skin.

What was built sent the sticky header code to all 31 newer skins whenever the switch was on. That decision was the agent's. It was not put to Sean, and no skin other than CHAPLIN was looked at with the switch on.

## Exposure

- Released in 0.7.1016D, tagged December 5. It stayed in every core release after that until 0.7.1039D.
- It showed only on sites with the Sticky Header switch on, and only on the newer skins.
- A browser check of all 31 newer skins, run on December 11, found the engine grabbing headers that were never meant to be pinned on PARADE, INSTANT CAMERA, SLICKR (its 284 px cover), SHOW N TELL, 52 CARD PICKUP, SCROLL and GALLERIA. Eight skins that mark their header for pinning also turned see-through with the switch on: 50 SHADES OF NOAH GREY, CHAPLIN (room 16409), GLIDE, IMPACT PRINTER, NEW HORIZON, ONYX, RATIONAL GEO and TRUE GRIT.
- Sites seen affected: allinthewrist.photoblogs.fyi and fauxlaroid.fyi. Which other sites have the switch on is in each site's database, which only Sean reads, so no other site is named here.

## Why every check passed it

The test added with the change checked that the sticky header code and its settings ARRIVED on a newer page. Nothing checked what they DID to that page. The suite, the review and the release gates all read code and markup. None of them looks at a rendered, scrolled page of each skin with the switch on. So the change was correct by every measure that existed, and wrong on the screen.

## How it was found

Sean, scrolling his own sites, a week after the release.

## The fix

Commit `cfc20baed`, in 0.7.1039D, removes the part of `33c19c868` that sent the sticky header code to the newer skins. The newer skins go back to 0.7.1015D's behaviour; classic pages are unchanged.

A full `git revert` of `33c19c868` (`1054f5794`) was tried first. It failed two newer checks: it brought back an inline style block that the added-style rule refuses, and a script address SS-1714 had removed. The rest of that commit had only moved code without changing behaviour, so only the delivery to the newer skins was removed.

Sean's ruling on the release, room 16469, December 11, 23:41: "MAKE THIS FUCKING FIX HAPPEN. BREAK RULES." On that waiver, two release steps were skipped for 0.7.1039D: the limit of 12 open branches (ten were archived; the count was then over by one) and the release tool's own second run of the full suite. The full suite had already passed on that exact commit (603 PASS, 0 FAIL, browser tests 58 of 58), Muse had reviewed it, and the admin screenshot gate had passed 15 of 15. The tag was made to the same format by hand and points at `cfc20baed`.

Sean published 0.7.1039D from SMACK CENTRAL at 23:52 MT. Read back live at 23:58: both allinthewrist.photoblogs.fyi and fauxlaroid.fyi were already on 0.7.1039D, the sticky header code was gone from their pages, and after scrolling the profile block scrolled away with the page instead of staying pinned over the photos. Only the home page of each was checked.

Until a site has 0.7.1039D, turning the Sticky Header switch off removes the pinned block on that site.

## Prevention

- A hotfix track (Sean's ruling, room 16444): a fix like this one ships as a sub-version of the last published build, with only the fix, so it does not wait behind other work.
- SS-1907 (Sean, room 16449; PM 16450): his standing rules made unmergeable, each proven by a planted violation. One of the three is per-skin visual baselines, so a change that alters how a skin looks fails unless the commit cites an order from Sean or the PM.

<!-- ===== SNAPSMACK EOF ===== -->
