<!-- SNAPSMACK_EOF_HEADER: Last non-empty line is the canonical SNAPSMACK EOF marker. -->

# 9. Outside services

DRAFT. What each is for was gathered from the source and the people working on
it. Which plan each is on, and which email address each account belongs to, was
NOT CHECKED; the owner can confirm those.

| Service | What the project uses it for | If it vanished |
|---|---|---|
| Cloudflare | DNS and the tunnel. Website hosting is PLANNED, on the free plan | Every address stops until DNS is moved |
| GitHub | The public source. Automatic checks are PLANNED | Every working copy holds the full history; push it elsewhere |
| Backblaze | Off-premises backup storage | Choose another and copy again |
| Brevo | Sending mail. NOT CHECKED which sites use it | Password-reset mail stops where it is used |
| Domain registrars | The names in section 1. NOT CHECKED which registrar holds which | A name that lapses can be taken by anyone. Renewals matter most |

The CMS needs none of these to run. A site needs a web server with PHP and
MariaDB or MySQL.

<!-- ===== SNAPSMACK EOF ===== -->
