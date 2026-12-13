# Yellow Alert disposable verification

**SS-1743 / SS-1744, room 16888.** Scope is loopback Central and three independently configured receiver endpoints. Two used the standard source tree from the tested SS-1203 tip, whose tree is identical to dev 08f5b28fd. One used the actual FEDISTRUCTURE 0.7.1039D release receiver and SQL schema. The FEDISTRUCTURE archive matched the published checksum B04CD222879370B4A6F4E74D798F4CE7D779C389FCE8DFACC122EE94A9436E2F. The photo club member build is unimplemented according to SS-1909. These are receiver endpoint fixtures, so full installer enrollment and authenticated push registration are outside this measurement.

## Results

| Check | Result |
| --- | --- |
| SMACKBACK from synthetic detector input | PASS. The real local breach handler saved a breach timestamp and recorded the synthetic source on each receiver. Individual detectors were outside this run. |
| Green below threshold | PASS. Central and all receivers stayed Green and no push occurred. |
| Automatic Yellow Slow and Yellow Fast | PASS. Both transitions issued a push and all three receivers returned success and applied both levels. |
| Durable receiver receipts | FAIL. Neither tested schema recorded any receiver receipt rows. The shipping receiver writes a row shape that differs from the canonical table. Its last-check setting and Central's latest delivery timestamp are updated. They do not retain a transition history with a shared identifier. |
| Failed delivery, duplicates and recovery | NOT CHECKED. SS-1743 stays open. |
| Photo club member variant and live fleet | NOT CHECKED. |

The [UTC timeline](loopback-timeline.json) contains the synthetic injection, application's local breach and diagnostic timestamps, Central's state change and fan-out entry, and each receiver's request arrival, database application and HTTP completion. Central state-change and receiver apply clocks came from fixture-only database triggers. Fan-out entry and request timing use fixture-only instrumentation. Application timestamps have second precision. The runs used disposable databases, loopback bindings and dummy credentials. Their sample latencies characterize the fixture only.

## Proposed fleet check for Sean's approval

First rerun the disposable test with durable, correlated events enabled. Verify that both successful and failed delivery retain a receipt or failure outcome, duplicate events do not change the result, and clearing the alert preserves its history. Complete the FEDISTRUCTURE receiver check on the deployed build and record whether the club build exists.

For a fleet check, schedule a short window with Sean and record the starting Central level and which sites opted in. Use synthetic events through the approved test intake, with one correlation identifier per transition. Record detector labels from the synthetic input and observe Central and each opted-in receiver from the logs. Sites may show Yellow until Central is restored to its starting state. Do not change site files or enrollment. Send no exercise event until Sean authorizes the window and impact.

After the readbacks, restore the starting alert level through the normal Central control. Verify that receivers return to the expected state, preserve the evidence, and report late, failed, skipped and duplicate deliveries individually. Allow 10–15 minutes for the push cohort and one configured polling interval for the polling cohort. Observe the polling interval before setting the end time.

<!-- ===== SNAPSMACK EOF ===== -->
