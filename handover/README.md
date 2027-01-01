<!-- SNAPSMACK_EOF_HEADER: Last non-empty line is the canonical SNAPSMACK EOF marker. -->

# Handover: how SNAPSMACK is set up, and how to keep it going

If the owner is no longer able to run the project and no one from their family
is available, someone else must be able to adopt it, change the keys and
addresses, and carry on.

It matters less who runs it than that someone keeps it alive for whoever needs
it. That is the point of putting the source out there. Anyone at all may fork
it, and that is welcome.

Described on 31 December 2026, at commit `acf5bc9bd` of the `dev` branch. Section
4 and the other changes listed in [CHANGES.md](CHANGES.md) are from 1 January
2027, at `6e92e020f`. Read in full by Codex and the PM, both AI agents, on that day.

## Where to start

- **Something is broken right now:** the next heading.
- **You want to run this project yourself:** [11-adopting.md](11-adopting.md).
- **You want to understand it first:** [01-map.md](01-map.md), then [02-request-paths.md](02-request-paths.md).

| File | What it covers |
|---|---|
| [01-map.md](01-map.md) | What exists and where it runs |
| [02-request-paths.md](02-request-paths.md) | How a visitor reaches a page; how a site finds an update |
| [03-releases.md](03-releases.md) | From a commit to a signed package |
| [04-skins.md](04-skins.md) | What a skin is, and how one reaches a site |
| [05-desktop-apps.md](05-desktop-apps.md) | The desktop tools |
| [06-central-and-fleet.md](06-central-and-fleet.md) | SMACK CENTRAL, hubs, Yellow Alert |
| [07-publishing-the-website.md](07-publishing-the-website.md) | How snapsmack.ca is changed |
| [08-backups.md](08-backups.md) | What is backed up, and restoring |
| [09-outside-services.md](09-outside-services.md) | Companies the project depends on |
| [10-working-method.md](10-working-method.md) | How the work is done, and the standing rules |
| [11-adopting.md](11-adopting.md) | Taking the project over |
| [CHANGES.md](CHANGES.md) | What changed in the setup, and when |

## How to read the labels

- **LIVE**: checked against the running system on the date given.
- **SOURCE**: read in the code at the commit above. Not watched running.
- **PLANNED**: decided or proposed, not in place.
- **NOT CHECKED**: nobody has confirmed it. Do not rely on it.

No password, key, token or private network address belongs in this folder. It
says where a secret is kept, never what it is. Any change to how the project is
set up updates this folder in the same commit.

## Start here if something is on fire

**1. snapsmack.ca does not load.**
Open `https://snapsmack.ca/releases/latest.json`. If that fails too, the
owner's server or the Cloudflare tunnel in front of it is down: check the
server is up, then the tunnel's status in Cloudflare. If that loads and a page
does not, the page itself is at fault: compare it with GitHub, section 7.
Installed sites keep running either way. They cannot check for updates until it
is back.

**2. Sites cannot update.**
Open `latest.json` (stable) and `latest-dev.json` (development) in the same
folder. Each names a version, a ZIP, a checksum and a signature. Open the ZIP's
address. If it is missing, the list is ahead of the package: section 3. If all
is there and one site still refuses, read that site's System Updates page; a
signature refusal means the package or the key is wrong. Never switch the check
off to get past it.

**3. A site says its files have changed (SMACKBACK).**
Believe it until shown otherwise. Ask whether an update or an upload happened at
that moment. Files must never be put on an installed site by FTP, because that
looks exactly like a break-in.

**4. The owner cannot sign in to a site.**
Use the sign-in page's password reset, which needs working mail. If mail is
down, there is one emergency route, and it needs a file the owner saved earlier:
`BREAK-GLASS-CARD.sbc`. They upload it to the site's main folder and open
`break-glass.php`. It works once. This is the one file that may be uploaded by FTP.
No hub and no agent may lock an owner out, or let themselves in.

**5. A key that lets an app into a site may have leaked.**
Sign in to that site, open Boring Ass Stuff → API Keys, and revoke it there. Do
not use the KEYS PLEASE desktop app for this yet: section 5.

**6. A site is lost or badly damaged.**
Stop changing it. Find its Recovery Kit and its original photo files. Both are
needed: the kit alone does not contain photographs. Restore to a spare site
first: section 8.

<!-- ===== SNAPSMACK EOF ===== -->
