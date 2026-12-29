<!--
  SNAPSMACK_EOF_HEADER
  Last non-empty line of this file MUST be the canonical EOF marker for this
  file type: an HTML comment containing five equals, a space, the literal
  string SNAPSMACK EOF, a space, and five equals.
-->

# SECAUDIT 065 - Injection and prepared-statement sweep

| Field | Value |
|---|---|
| Audit ID | 2026-11-08-065 |
| Audit date | 2026-11-08 |
| Read point | SnapSmack 0.7.988D at the audited source revision |
| Scope | Production PDO call sites, prepared statements, direct queries and execution, dynamic fragments, search patterns, ordering, limits, and package-derived schema execution |
| Method | Automated classification of 2,877 PDO call sites followed by hand-reading of value-carrying and high-risk shapes |
| Status | AUDIT COMPLETE. No working SQL-injection path was found. Updated 29 December 2026: A2 and A3 are fixed and released; A1 (MEDIUM) and A0 (LOW) remain open. |

## Executive summary

The sweep classified 2,877 production PDO call sites and hand-read the dynamic-looking patterns surfaced by that inventory. It found no working SQL-injection path in the classified call sites. No request superglobal was found reaching SQL text, every reviewed database connection disabled emulated prepares, and user values at inspected prepared-statement sites reached SQL through placeholders.

That result is deliberately narrower than a claim that injection is impossible. This was a source-pattern review at one fixed revision. It did not send attack payloads to a live site, use a production database, or prove that every possible stored or multi-function flow was visible to the method.

## Census

| PDO shape | Total | Fully static SQL text | Other classified shapes |
|---|---:|---:|---:|
| `prepare()` | 1,743 | 1,582 | 161 |
| `query()` | 889 | 796 | 93 |
| `exec()` | 245 | 205 | 40 |
| **Total** | **2,877** | **2,583** | **294** |

The non-static shapes included placeholder-list builders, fixed-fragment query builders, whitelisted ordering, integer-cast and clamped limits, schema DDL, and other bounded constructions. Each HIGH candidate and each possible release-door item received a second read.

## Findings

### A0. No central query enforcement boundary - LOW structural - OPEN

The database layer exposes raw PDO. The strong result therefore depends on project-wide discipline rather than an architectural boundary that rejects new unsafe query shapes.

No urgent rewrite is recommended. A thin wrapper or source gate for newly introduced dynamic SQL would make the convention enforceable.

### A1. Search wildcard characters are not escaped - MEDIUM semantic and performance - OPEN

Search terms are bound parameters, so this is not SQL injection. However, user-supplied percent and underscore characters retain wildcard meaning. A visitor can therefore widen a search beyond the literal term requested and increase scan cost.

The current development line still contains search predicates without an explicit escape contract. Remediation requires one shared literal-search helper, explicit SQL escape clauses at affected sites, and regression coverage before a broad edit.

### A2. Server datetime is interpolated into a public query - LOW brittle shape - FIXED

A server-generated date is interpolated into a public landing query. The value is controlled by the server and the reviewed construction is not injectable. Binding it would remove an unnecessary dynamic shape and make later changes safer. When this record was first published, the shape remained present on the development line.

**Fixed, recorded 29 December 2026.** The date is now a bound parameter (commit `aff27254d`), first released in 0.7.1054D and carried by the published 0.7.1055D. Test: `ss2165-landing-nav-date-bound-mariadb-regression.php`, 10 checks, PASS on a real MariaDB database: the landing page and single-post navigation show the same published posts in the same order, with future and draft posts left out. (SS-2165)

### A3. Prepared lookup is followed by an interpolated integer re-query - LOW control flow - FIXED

An administrative asset path performs a prepared lookup and then an extra query containing an integer-cast identifier before performing the prepared lookup again. The integer cast prevents injection, but the duplicate control flow is brittle and obscures which result is authoritative. When this record was first published, the redundant query remained present on the development line.

**Fixed, recorded 29 December 2026.** The asset delete now uses its one prepared lookup (commit `74cc4e689`), first released in 0.7.1054D and carried by the published 0.7.1055D. Test: `ss2166-central-asset-delete-single-lookup-mariadb-regression.php`, 10 checks, PASS on a real MariaDB database: the remove action uses one lookup, updates the asset list and leaves the other assets in place. The copy of this file in service on SMACK CENTRAL was matched to the released file by hash, read-only, on 29 December 2026. (SS-2166)

## Recorded trust assumptions

### A4. Signed package schema execution - DESIGN NOTE

The updater executes schema text from a release package. The security boundary is package authenticity and signature verification, not request input at the database call. No injection fix is proposed by this audit; the finding records the trust dependency that must remain protected.

### A5. Database-enumerated table identifiers - LOW recorded shape

Backup and export paths construct table queries from identifiers returned by the database's own table enumeration. The reviewed source is bounded and administrator-only. The shape is safe as reviewed; it must be re-evaluated if the identifier source changes.

## Remediation status

- No working injection path found in the classified sites.
- Central enforcement boundary: OPEN.
- Literal wildcard handling: OPEN.
- Server-date binding cleanup: FIXED (29 December 2026 update).
- Redundant administrative re-query cleanup: FIXED (29 December 2026 update).
- Signed-package and database-enumerated identifier findings are recorded trust assumptions, not demonstrated injection defects.

## Verification and limits

The review did not run attack payloads, did not use a production database, and did not exercise an installed site. Its call-site arithmetic and classifications were checked during filing, but Codex did not independently repeat the entire 2,877-site source sweep. No door-rule finding was identified.

## Authorship

Muse performed the primary injection sweep and hand-read the high-risk candidates. Codex verified the supplied census arithmetic, reconciled the named findings against the current development line, and prepared this public record. Claude Code, an AI agent, prepared the 29 December 2026 update at the project manager's request, from the published text of this record; Muse reviewed it. This is AI-assisted security work under Sean McCormick's ownership and approval authority.

<!-- ===== SNAPSMACK EOF ===== -->
