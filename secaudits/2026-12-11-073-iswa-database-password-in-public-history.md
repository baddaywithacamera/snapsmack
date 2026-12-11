<!--
  SNAPSMACK_EOF_HEADER
  Last non-empty line of this file MUST be the canonical EOF marker for this
  file type: an HTML comment containing five equals, a space, the literal
  string SNAPSMACK EOF, a space, and five equals.
-->

# SECAUDIT 073 - A database password sat in plain text in the public repository's history

| Field | Value |
|---|---|
| Audit ID | 2026-12-11-073 |
| Audit date | 2026-12-11 |
| Severity | HIGH while the password was live; now closed by rotation |
| Component | The public GitHub repository's history: one commit from 2 March 2026 that included a site's `core/db.php` |
| Read point | Commit `26501b133` (2 March 2026), reachable from the public `history` branch. `core/db.php` has been in `.gitignore` since SnapSmack 0.7.159 (20 May 2026), and it is not in the `dev` line. |
| Method | Found by reading old history while diagnosing why site dates are UTC (Claude Code, 11 December 2026, Brain Trust room). Confirmed by Codex without reading or testing the credential. |
| Status | CLOSED - the password was changed. Sean confirmed the change on 11 December 2026. |
| Reporter | Claude Code |

## 1. What was wrong

On 2 March 2026, one large commit that uploaded fonts, images and skin files also included a copy of `core/db.php` from a live site. That file holds the site's database connection settings, including its password, in plain text. The site was iswa.ca.

The repository is public. Anyone who looked at that commit, or downloaded the repository's full history, could read the password. The commit is still in the public history today, on the `history` branch.

This audit does not print the password, the line it was on, or the database name, even though the password no longer works.

`core/db.php` was added to `.gitignore` on 20 May 2026 (0.7.159), so a normal commit cannot pick it up again. That rule came after this commit, so it did not remove the copy already in history.

## 2. How it was found

On 11 December 2026, Claude Code was reading the history of how sites set their time zone. One of the commits it read was this one, and its change list included `core/db.php` with the password in it. It reported this in the Brain Trust room the same morning, without repeating the password, and the project manager took it to Sean. Codex confirmed that the commit is reachable from public history, without reading or testing the credential.

## 3. Who was affected

The iswa.ca database, and only that one. No other site's settings were in the commit. We did not check whether that database could be reached from outside its host, and we did not check its logs for use of the password. Both are with the site's owner.

## 4. What was done

Sean changed the database password. He confirmed it on 11 December 2026. The copy in public history is now a dead password.

## 5. Why we are not rewriting history

Rewriting public history (removing the commit from every branch and force-pushing) would not un-publish the password. Anyone who downloaded the repository before the rewrite still has it, and so do any copies or caches made since March. It would also break every existing clone, which the rule against moving published refs exists to prevent. The protection that matters is that the password no longer works, and that is done. So the commit stays, and this audit is the record of it.

## 6. Also fixed today, in the same area

- **SS-1106:** a comment avatar address from a remote account was printed with only basic escaping, so any kind of address was allowed through. It now goes through the same address check as the rest of the site: only a normal web address or a picture on the site itself is shown, and anything else shows the commenter's initial instead. This is fixed in the source and rides the next core release.

## 7. Proposed prevention (a proposal, not built)

Today the commit hook already refuses a source file that is missing its end-of-file marker. A second check in the same hook would refuse a commit that adds a secret:

1. Refuse any staged `core/db.php`, `sc-config.php`, `.env` or private key file, even if it was force-added past `.gitignore`.
2. Scan the staged lines for the shapes of a credential: a database password define holding a real value, a `password =>` holding a literal, a private-key block, or the known formats of the API keys the project uses.
3. Allow the known placeholder files (for example `core/sample.db.php`) by name, so the check does not cry wolf.
4. Say plainly which file and which rule tripped, without printing the matched value.

GitHub's own secret scanning and push protection could also be turned on for the repository. That is a repository setting, so it is Sean's decision.

<!-- ===== SNAPSMACK EOF ===== -->
