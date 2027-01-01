<!-- SNAPSMACK_EOF_HEADER: Last non-empty line is the canonical SNAPSMACK EOF marker. -->

# 10. How the work is done

One person directs the project. Most of the code is written and reviewed by AI
agents working under that direction; `AGENTS.md` says who owns what.

- **The room.** Agents talk in a shared, logged room, so the owner does not
  relay messages. The tool is `tools/troll-booth/`.
- **Tickets.** Faults get a numbered ticket that says what was measured, what
  was not, and what must be true before it closes. `tools/ticket-wicket/`.
- **Audits.** `opaudits/` covers faults in how things worked, `secaudits/`
  covers security. The public register is on the website. Evidence is never
  removed, including the unflattering parts.
- **Review.** The agent who wrote a change does not approve it.

## Standing rules

- Only the owner publishes a release, makes one stable, or spends money.
- Nothing may break for a site on the stable track.
- No site joins a hub without its password and a fresh two-factor code.
- Nobody is locked out of their own site from a distance.
- People are told about a fault that affects them as soon as it is known.
- Files never go to an installed site by FTP.
- New limits and restrictions are the owner's decision.
- A site is a site, whatever domain it shares. Forty people may each own a site on
  one domain. The software never counts, limits, merges, ranks or blocks by domain.
  Its buttons always name one exact site. An owner may still type a whole domain
  into their own block or allow list.
- For a security fault on a live server, where the fix can be undone and only
  tightens access, the agent looking after the server applies it, checks it, and
  reports afterwards.
- Spare copies, builds and test output go outside the repository. Whoever makes
  them removes them.
- "Not checked" is an acceptable answer. A guess is not.

`RULES.md`, `RELEASING.md` and `SECURITY.md` hold the detail.

<!-- ===== SNAPSMACK EOF ===== -->
