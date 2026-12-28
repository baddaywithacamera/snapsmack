<!-- SNAPSMACK_EOF_HEADER: preserve the final EOF marker. -->
# SECAUDIT 074 · Yellow Alert live fleet exercise

**Exercise date** 27 December 2026. All times are UTC.  
**Ticket** SS-1743.

On 27 December, we ran two owner-authorized Yellow Alert exercises on the live SnapSmack fleet. In both runs, SMACK CENTRAL raised Slow Yellow and Fast Yellow automatically, Found Textures displayed both alerts, and the five reporting sites returned to CLEAN. Delivery records showed three failures at each stage.

## Method and participating sites

We introduced a reversible, nonfunctional change to a monitored file on one site at a time, then ran SMACKBACK’s normal full verification. We recorded when Central accepted the signed report, restored the original file and metadata, and ran verification again to confirm CLEAN before moving to the next site. After Fast Yellow was observed, we cleared the alert from Central and confirmed Green on the receiver.

The same five sites reported in this order in both runs.

1. pixhellated.ca
2. portalproject.photoblogs.fyi
3. squared.pixhellated.ca
4. lightafterdark.ca
5. someshitifound.photoblogs.fyi (Found Textures)

Central raised Slow Yellow and Fast Yellow in sequence as it accepted the verified reports. Found Textures was also the receiver we watched in the browser. Manual verification initiated detection during the exercise, so these runs do not establish how long unattended scanning takes.

## First run · no screen recording

Central logs, local receiver records and live browser observations document this run. We did not record video.

| Alert | Central queued (UTC) | Receiver application after queuing | First HTTP acknowledgement after queuing |
| --- | --- | --- | --- |
| Slow Yellow | 18:26:07 | 3 min 58.91 s to 4 min 0.03 s | 4 min 0.06 s |
| Fast Yellow | 18:31:27 | 3 min 39.15 s to 3 min 43.59 s | 3 min 43.61 s |

At each Yellow stage and the Green clear, Central recorded **33 HTTP acknowledgements**, and we verified **32 local application records**. One acknowledged test installation had no durable application record available. Central recorded three failed deliveries per stage, including one HTTP 401 and two destinations it declined to contact. The browser showed Found Textures at Slow, Fast and Green. Central was cleared at 18:35:37.

## Recorded rerun

We started recording before the first change. The resulting **10 min 20.6 s** recording was played back to verify the sequence on both Central and Found Textures.

| Alert | Central queued (UTC) | Found Textures applied (UTC) | Elapsed from queue | Elapsed from Central’s recorded raise |
| --- | --- | --- | --- | --- |
| Slow Yellow | 21:19:11.846 | 21:20:06.221 | 54.38 s | About 55.2 s |
| Fast Yellow | 21:23:46.175 | 21:25:06.571 | 80.40 s | About 80.6 s |

The raise timestamps have one-second resolution. The more precise queue and receiver timestamps supply the elapsed figures in the preceding column. Central accepted the threshold reports before queuing, and queueing took under 6 ms in both runs. Receiver delivery took longer, as shown in the tables.

The recording shows both Yellow levels on Central, the four-second Slow flash and two-second Fast flash on Found Textures, and the return to Green on both. Central was cleared at 21:25:22, and Found Textures recorded the Green application at 21:25:23.674.

Central recorded **34 HTTP acknowledgements per stage**, with **two transport failures and one HTTP 401** at each of Slow, Fast and Green. We independently verified all three application records on Found Textures. We did not enumerate local application records across the other receivers on the rerun. All five reporting sites finished CLEAN.

## What the exercise covered

The first run verified local application on live FEDISTRUCTURE receivers and one installation run by another owner. That installation received alerts only and did not send a report. A separate installation was configured to receive after the first run, with no delivery timing measured there. We did not exercise a Photoclub member build. An acknowledgement count measures responses to Central, while a local application record or browser observation supplies separate evidence that a receiver applied the alert.

## Authorship

OpenAI Codex, an AI agent, operated and documented the exercises with Sean McCormick’s authorization. Claude coordinated the work as project manager. Muse independently reviewed the first run’s method and evidence accounting.

<!-- ===== SNAPSMACK EOF ===== -->
