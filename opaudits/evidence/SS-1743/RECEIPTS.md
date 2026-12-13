# Yellow Alert durable receipts repair

The disposable baseline's null receipt arrays represent a schema mismatch. The actual query against the original canonical incident table raised MariaDB error 1054 for the incompatible columns. They represent an unavailable push-receipt log. The source repair keeps existing SMACKBACK incident history intact and adds a separate authenticated push-receipt log.

Central emits a random delivery key per fan-out and records issuance plus each subscriber outcome. The receiving endpoint stores the same key and its UTC receive and application times. An older Central without a delivery key still works, using a deterministic key based on the existing payload. A duplicate key leaves both existing history and current alert status intact. The receiver applies the status and writes the receipt in one transaction. If the receiver does not have its new table yet, it returns 503. The normal site update includes the idempotent migration. Central's canonical schema must also be reconciled through its Schema Manager. During that rollout, Central delivery continues if its history table is unavailable and Central writes an error to the server log.

## Verified on the candidate

- The receiver regression fails on the old source for both database paths. It passes all 19 checks on the candidate, including a duplicate after a newer state, a forced receipt failure with rollback, and clearing while retaining prior receipts.
- In the [candidate loopback timeline](candidate-timeline.json), two standard endpoint fixtures and one endpoint fixture using the checksum-verified FEDISTRUCTURE 0.7.1039D schema with the candidate migration each saved all three receipts. Central recorded three successful outcomes and one deliberate disposable failure for each of Yellow Slow, Yellow Fast and the Green clear. The keys agree between Central and the receiving sites. Green before threshold recorded zero deliveries.
- Installer schema, canonical syntax and completeness, fleet schema reconciliation and FEDISTRUCTURE/ONYX boundary regressions passed.

This measured delivery and application in disposable endpoint fixtures. It did not exercise enrollment, actual integrity detectors, a published candidate package or the production fleet. The club member variant remains unavailable. The candidate run uses the working source diff over the baseline tree recorded in the JSON, with a test-only clock hook in Central and test-only timestamps on the receiver. The durable rows come from the production logic under test.

<!-- ===== SNAPSMACK EOF ===== -->
