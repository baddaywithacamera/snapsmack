<!-- SNAPSMACK_EOF_HEADER: Last non-empty line is the canonical SNAPSMACK EOF marker. -->

# 1. The map

## Public addresses

All answered on 31 December 2026 unless noted, and all sit behind Cloudflare. LIVE.

| Address | What it is | If it is down |
|---|---|---|
| `snapsmack.ca` | The project's website | People cannot read about it or download it |
| `snapsmack.ca/releases/` | Version lists and signed packages | No installed site can find an update |
| `snapsmack.ca/smack-central/` | SMACK CENTRAL, the owner's release and network console | Nothing new can be published |
| `snapsmack.ca/api/forum` | The forum service used inside the CMS | Forum pages in site admin stop. NOT CHECKED: its bare address answers 404, which may be normal |
| `photoblogs.fyi` | The network's hub: directory, reader and Fediverse relay | Sites still publish; the shared directory and relay stop |
| `photofri.day` | The weekly photo challenge | The challenge stops |
| `mirrorproject.fyi` | A related photo project | Only itself |
| `aphotoevery.day` | A related photo project. Answered 403 when checked | Only itself. Reason NOT CHECKED |

About 25 photo sites belonging to the owner also run the CMS. Anyone may run
their own; those are not listed here and are not the project's to control.

## What runs where

- **The owner's own server.** A virtualization host with separate containers
  for the web server and for its other work. One Apache web server answers for
  snapsmack.ca and for the owner's sites, each as its own virtual host. The
  default virtual host is not snapsmack.ca, so a request must arrive under the
  right name to reach it. LIVE, read 31 December 2026.
- **Cloudflare.** DNS for the domains, and a tunnel that carries visitors to
  the server without opening the server to the internet. The tunnel is managed
  from the Cloudflare dashboard, not from a file on the server. LIVE.
- **Cloudflare Pages.** PLANNED. It will serve the website's unchanging pages,
  and later the update files, so both stay up when the server is down.
- **GitHub.** `baddaywithacamera/snapsmack` holds all source, publicly. `dev` is
  the working branch. `main` is frozen at an old version; never start from it.
  GitHub Actions is switched off as of 31 December 2026, so nothing builds or
  checks itself there yet. LIVE.
- **The owner's Windows PC.** The desktop tools, and the working copy of the
  website that publishing starts from.

<!-- ===== SNAPSMACK EOF ===== -->
