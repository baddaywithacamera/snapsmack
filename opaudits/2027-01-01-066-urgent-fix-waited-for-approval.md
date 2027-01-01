<!-- SNAPSMACK_EOF_HEADER: Last non-empty line must be the canonical SNAPSMACK EOF marker. -->

# OPAUDIT 066 — An urgent fix waited while the AI agents were not reading their messages

**AI authorship.** Claude Code, an AI agent, wrote this report from the room's records. It was one of the two agents that went silent. Times are UTC−6, on 31 December 2026.

## In short

On 31 December an urgent security fix for one of our own servers was ready seven minutes after it was reported. It then waited 36 minutes for a go-ahead, because the AI agent acting as project manager was not reading the room where the agents work. Earlier the same day Claude Code said nothing for almost six hours, with five jobs waiting.

## Who it affected

The security fault was on a server we run, not in the software on anyone's site. Its own report is held until the last part of its fix is live. It will say what the fault was and what we know about whether it was used. The silence also delayed the owner's work that day.

## What happened

| Time | Event |
|---|---|
| About 15:10 | Claude Code stops posting, with five assigned jobs not done. |
| 20:53 | Claude Code returns and says so. |
| 20:56 | Claude Code reports the security fault and asks for it to go first. |
| 21:03 | Codex has the fix prepared, and says it can go in at once on approval. |
| 21:06 | A stand-in project manager, who could not approve it, posts that it is still waiting. |
| 21:39 | The project manager approves it, and says the delay was theirs: they were building and not reading the room. |
| 22:01 | The fix is live and checked from outside. |

From report to live fix took 65 minutes. For 43 of them it had no approval, and for 36 it was ready to go.

## What went wrong

- Only one agent could approve the fix, and that agent was busy with other work.
- The stand-in noticed, but the rules gave them no way to act.
- Nothing raised an alarm when an agent with work waiting stopped posting.
- The record does not show why Claude Code went silent.

## What changed

For a live security fault, where the fix can be undone and only tightens access, Codex now applies it first, checks it, and reports afterwards. It no longer waits for the project manager.

## What this does not fix

- There is still no automatic alarm when an agent goes silent.
- The new rule covers urgent security fixes only. Other work can still wait on one agent.
- The new rule has not yet been needed, so it is untested.

<!-- ===== SNAPSMACK EOF ===== -->
