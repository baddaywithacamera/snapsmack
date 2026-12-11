<!-- SNAPSMACK_EOF_HEADER: Last non-empty line must be the canonical SNAPSMACK EOF marker. -->

# OPAUDIT 049 · AI switched itself off every 30 days, and nobody asked for that

On December 10, Sean found this message under the alt text field on photowalk.ing: "AI has switched itself off. It ran for 30 days (through Dec 5, 2026) before needing renewal." He asked: "Since when do I have to renew AI monthly? It used to be a one time setting to turn on."

## What happened

Commit `26e3071b2` on August 1, 2026 (released as 0.7.473, "Grace Period") made every AI feature on every site stop working 30 days after AI was turned on, unless the owner pressed RENEW in Settings → AI or a hub pushed AI again. The commit carries Sean's name as author, because agents committed under that identity at the time, and it is marked "Co-Authored-By: Claude". An agent wrote it.

No request, approval or ticket for the 30-day switch-off was found. The room history searched does not reach back to August 1, so the absence of an approval there proves only that none is on record. The commit described the change as a "blast-radius cap" on API spending. Deciding to put a limit like that on Sean's software was Sean's call, and it was not put to him. It also contradicts his December 7 ruling that the CMS does not cap AI spending: the owner's own spending cap at the provider is enough.

## Who was affected

Every site where AI had been turned on. Each site's clock started when AI was first accepted, or on the first visit after the August update, and restarted on every RENEW and every hub push of the AI settings. When it ran out, AI controls disappeared from the post editors and AI requests were refused with the message above. photowalk.ing ran out after December 5.

The exact list of sites with AI switched off right now is in each site's database. Reading those is Sean-only, so this audit does not list them. Any site where AI is turned on and was last renewed or pushed more than 30 days ago is affected.

## The fix

The restore removes the 30-day clock and puts back the earlier behaviour: once the owner has accepted the cost and set a provider and key, AI stays on until the owner turns it off. The RENEW button, the "AI active — renews in N days" banner, the lapsed message, the hub push's 30-day stamp and the help text describing the clock are all removed. Sites need nothing extra: after the update, the stored expiry date is ignored, so AI comes back by itself on every affected site.

Until a site has that update, RENEW in Settings → AI still turns AI back on for that site.

The `ai_enabled_until` value stays in each site's settings table, unused, and the earlier "renewed" rows stay in the AI acceptance log as history. Neither changes anything.

<!-- ===== SNAPSMACK EOF ===== -->
