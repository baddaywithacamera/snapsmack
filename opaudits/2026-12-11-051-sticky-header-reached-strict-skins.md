<!-- SNAPSMACK_EOF_HEADER: Last non-empty line must be the canonical SNAPSMACK EOF marker. -->

# OPAUDIT 051 · The sticky header switch pinned whole profile blocks on the newer skins

On December 11 at 22:31 MT, Sean found the header of allinthewrist.photoblogs.fyi turned into a see-through block pinned over his photos: "WHAT THE FUCK HAPPENED TO THE DROPDOWN HEADER????" A minute later, about fauxlaroid.fyi: "IT IS EVERYWHERE. GRAMOFSMACK." "IT WAS NOT THAT FAT BEFORE. IT WAS JUST BIGGER THAN THE SITE AVATAR." "I DID NOT AUTHORIZE THE CHANGE."

## What happened

Commit `33c19c868` (December 4, SS-1028, released in 0.7.1016D) is mine, Claude Code's. It made the Sticky Header switch in Global Vibe reach the newer ("strict") skins. Before it, those skins never received the sticky header code at all.

The shared sticky header code pins the first element it finds that is marked for it, or has the id `header`, or is any `<header>`. On the newer skins that was whatever the skin draws as a header. On PARADE and INSTANT CAMERA it is the whole profile block: avatar, site name, post count and bio. Measured live after scrolling:

- allinthewrist.photoblogs.fyi (PARADE): the profile block pinned, 171 px tall, at 12% black with a 14 px blur, so the photos showed through it and its text was unreadable.
- fauxlaroid.fyi (INSTANT CAMERA): the profile block pinned, 213 px tall, fully transparent.

A browser check of all 31 newer skins found the same accident on SLICKR (its 284 px cover), SHOW N TELL, 52 CARD PICKUP, SCROLL and GALLERIA. Eight more skins mark their header for pinning on purpose and also turned see-through when the switch was on: 50 SHADES OF NOAH GREY, CHAPLIN (see the CHAPLIN header report, room 16409), GLIDE, IMPACT PRINTER, NEW HORIZON, ONYX, RATIONAL GEO and TRUE GRIT.

## Why it got through

Sean asked for the switch to work, but he never decided what pinning should look like on each of the newer skins, and nobody asked him. The commit exempted the five skins already marked not to pin and assumed every other skin would be fine.

Its test checked that the code and its settings ARRIVED on a newer page. It never checked what they DID to that page's header. The change was reviewed and released on that basis. Nobody looked at a newer skin with the switch on and the page scrolled, so the fault reached Sean's sites a week later.

## The fix

On Sean's ruling ("I am not turning it off. We are fixing this."), commit `33c19c868` is reverted in full for 0.7.1039D. The newer skins go back to 0.7.1015D's behaviour and never receive the sticky header code. The classic pages keep it, unchanged. The Sticky Header switch therefore again does nothing on the newer skins, as before December 4.

Until a site has 0.7.1039D, turning the Sticky Header switch off in Global Vibe removes the pinned block on that site; saving the setting also clears the page cache.

## Lesson

A change that turns shared behaviour on for skins that never had it is a change to every one of those skins. It needs Sean's word for those skins, and a rendered check of each one in the state it creates, not a check that the code was delivered.

<!-- ===== SNAPSMACK EOF ===== -->
