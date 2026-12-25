<!-- SNAPSMACK_EOF_HEADER: Last non-empty line must be the canonical SNAPSMACK EOF marker. -->

# Writing an OPAUDIT

An OPAUDIT is the public record of something we got wrong. The full report
lives in this folder. Its short summary goes on snapsmack.ca's DING DONG BELL
page (`projects/snapsmack-ca/ding-dong-bell.php`). Sean asked on 25 December
2026 (PM, room 20601) for the summaries to stop being brusque; these rules
came from that.

## The summary on the page

Write it in plain words, for someone who runs a SnapSmack site and does not
read code. It answers five questions, in this order where it reads naturally:

1. **What broke.** What a person would have seen or lost, not the CSS
   property or the commit. "The Info tray showed a solid dark box instead of
   the map", not "a solid fill was exposed".
2. **Who it affected.** Which skin, which sites, which setting had to be on.
   If the report does not say which sites, do not name any.
3. **How long.** When it started and when it was found, with the dates the
   report or git history gives. If the start is not recorded, say so.
4. **What was fixed.** What the fix does for the site, and in which release.
5. **What is still unchecked.** Name each open check: the package, a live
   site, the owner's acceptance, other pages. Unknown is never a pass.

Rules:

- **No new claims.** Every sentence comes from the full report or from git
  history the report names. If the summary needs a fact the report lacks,
  fix the report first.
- **Numbers carry their meaning.** Say what a measurement compared. A figure
  from "published page against the fix" must not be presented as the size of
  the fault.
- **No shorthand a reader cannot follow.** Not "the revised source passed
  repeatability", but what was repeated, how often, and what it showed.
- **Say who did it when an agent did something unasked.** "An AI agent made
  this change; nobody asked for it."
- **Every heading carries its number:** `OPAUDIT 0nn — title`.
- **The date is the day the report was written.** If a report is renumbered
  later, the summary says so.
- **A number that is not published still gets an entry,** saying it was not
  published and, if known, why.

## Changing a summary later

The page promises that entries are never quietly rewritten. A summary that is
changed after it is published ends with `Summary revised <date>.` and the full
report keeps its own history. Do not delete what a summary used to say from
the report; correct it there in the open, as OPAUDIT 052 does.

<!-- ===== SNAPSMACK EOF ===== -->
