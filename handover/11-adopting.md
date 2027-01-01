<!-- SNAPSMACK_EOF_HEADER: Last non-empty line is the canonical SNAPSMACK EOF marker. -->

# 11. Adopting the project

You need nobody's permission. There are two ways in.

- **Route A.** You have been given the existing accounts, and you carry on as
  the same project.
- **Route B.** You have only this public repository. You run the same software
  under your own name, with your own keys and addresses.

Route B is not second best. The software is meant to outlive any one host.

## Route A: you have the accounts

What each one controls. The accounts are in section 9; who holds the sign-ins is
not written here.

| Account | What it lets you do |
|---|---|
| Domain registrars | Keep the names alive. Without them nothing else matters |
| Cloudflare | Say where each name points; run the tunnel |
| GitHub | Change the source and make releases from it |
| The server | Everything the public sites serve |
| SMACK CENTRAL | Build, sign and publish |
| The owner's password manager | The root key and the recovery codes |
| Backup storage | The off-premises copies |
| Mail service | Password-reset and notice mail |

Do these in order:

1. Check every domain's renewal date, and pay any that are close.
2. Move each account to your own email address and two-factor device. Do the
   registrars, Cloudflare and GitHub first.
3. Confirm a recent backup exists and restore one to a spare site: section 8.
4. Change the server's passwords and SMACK CENTRAL's sign-in.
5. If you cannot be sure who has seen the release key, replace it. Section 3
   says where the keys are. SMACK CENTRAL's Release Packager publishes a notice
   signed by the **root** key, and sites accept the new release key because of
   that signature. SOURCE: `updater_fetch_key_rotation()` in `core/updater.php`.
   Keep the root key safe: without it, no site can be told of a new release key.
6. Publish nothing until you have made a development release and updated one
   spare site with it.

## Route B: you have only the repository

Installed sites do **not** follow you automatically, and must not. Each holds a
public key and accepts only packages signed by its partner. That is what stops a
stranger taking over everyone's site, and it protects your users the same way
once they have chosen you.

### What to do

1. Fork from `dev`. Not from `main`, which is an old version.
2. Choose a name, and get a domain and a web server with PHP 8.3 or later and
   MariaDB or MySQL.
3. Make **two** new Ed25519 key pairs: a release key and a root key. Keep both
   private halves out of the repository, and the root one off every server.
4. Change every item in the tables below.
5. Set up your own SMACK CENTRAL from `smack-central/`, starting with
   `sc-setup.php`.
6. Search for what is left. This should find only history, credits and licence text:

   ```
   git grep -n -i -E "snapsmack\.ca|photoblogs\.fyi|baddaywithacamera|c72e35ffd5a6|3287b9b29257"
   ```

7. Build a package, install it on an empty site, then publish a second version
   and update that site from it. Until that works, tell nobody to move.

### Keys to replace

Every copy must change. A missed one leaves something trusting the old key.

| File | What |
|---|---|
| `core/release-pubkey.php` | The release public key an installed site uses |
| `core/updater.php` | The fallback copy, `SNAPSMACK_UPDATER_CANONICAL_PUBKEY`, and the root key, `SNAPSMACK_ROOT_PUBKEY` |
| `setup.php` | `SETUP_RELEASE_PUBKEY`, used by a first install |
| `fedup.php` | `FEDUP_RELEASE_PUBKEY`, used when installing the network services |
| `smack-central/sc-release.php` | The root public key, `$root_pub_hex` |
| `tools/protect-the-package/ptp_rotation.py` | `FLEET_ROOT_PUBKEY` |

### Addresses to replace

| File | What it is for |
|---|---|
| `core/updater.php` | Version lists, key-change notice, and the two check-in addresses |
| `core/skin-registry.php`, `install.php` | The skin lists. `install.php` also saves the address into each new site's settings |
| `core/asset-sync.php`, `core/site-files.php`, `core/font-provider.php` | Shared scripts, styles and fonts |
| `core/smack-vax.php` | Signed repair files |
| `core/network-alert.php`, `migrations/migrate-network-alert.sql` | Yellow Alert |
| `assets/js/ss-engine-thomas.js` | The counter told when someone finds Thomas. Update its checksum in `assets/ASSET-INVENTORY.json` too |
| `core/ste-client.php` | The shared list of abusive commenters |
| `core/fediverse.php` | The relay a site joins by default, and the hub's curator account |
| `core/photoblogs-directory.php`, `core/curator-directory.php` | The blog directory and its hub |
| `core/smackcast-relay.php` | A name written into relay messages |
| `smack-forum.php`, `smack-central/sc-forum.php` | The forum service |
| `setup.php`, `fedup.php`, `install.php` | Where a first install downloads from |
| `smack-back.php`, `smack-help.php` | The privacy contact address, and help text |
| `smack-central/` (`sc-config.sample.php`, `sc-setup.php`, `sc-release.php`, `sc-skins.php`, `sc-deploy-assets.php`) | Your server, release folder and GitHub repository |
| `tools/_build/` (`build-install-package.php`, `build-skin-package.php`, `sign-release.php`) | The download addresses written into packages |
| `tools/protect-the-package/ptp_skins.py` | Where signed skins are published |
| `tools/hub/board_lord/config.py`, `tools/forum-cli/fc.py` | The forum, for the desktop tools |
| `tools/proxvox/server/` | Only if you use that upload tool |
| `stats.php` | Which website may read a site's public numbers |
| `smack-central/sc-update.php` | The website folder that SMACK CENTRAL writes to |
| `projects/snapsmack-ca/`, `tools/_build/pages/wrangler.toml` | The website and its hosting |
| `core/footer.php`, `core/skin-render-helpers.php`, `core/public-profile.php`, `error500.php`, `rss.php`, `pixelfed-api.php`, `photochallenge-hof.php`, the admin theme manifests in `assets/adminthemes/`, and some admin pages | Links, credits and wording only. Keep the credit the licence asks for |

### One more change, so people can move to you

A site that moves to you brings its saved settings, including the old project's
skin list address. There is no box in the admin to change it, and your version
would take it for the owner's own choice and read only that list.

In `core/skin-registry.php`, find `skin_registry_is_custom_url()` and add the old
addresses to its `$not_custom` list, beside yours:

```
'https://snapsmack.ca/releases/skins/registry.json',
'https://snapsmack.ca/skins/registry.json',
```

Moved sites then use your list, and an owner who really chose their own feed keeps
it. Some hub pages in `smack-multisite.php` read the saved address without that
check; look at each place it names `skin_registry_url`.

### How far this has been tried

On 31 December 2026 a practice copy was renamed by changing only the files listed
here, with throwaway keys. Its updater accepted a package signed with its own key
and refused one signed with another key, and one that had been altered. The
practice found two addresses missing from these lists, since added. It was not put
on a web server, and its SMACK CENTRAL was not set up, so step 7 still matters.

## If you own a site and want to move to the new project

Your photographs, posts and settings are yours. You are not locked in.

Keep the old site running until the new one is right.

1. On the old site: Boring Ass Stuff → Backup & Recovery → export a **Recovery
   Kit**. It does not contain your photographs.
2. Copy your original photo files as well.
3. Install the new project's version on an **empty** site. Do not install it
   over the old one.
4. Put the photo files in the same folders they had before.
5. Sign in, open Backup & Recovery, and import the kit. It asks for the new
   site's password, a two-factor code, and the site's address typed out.
6. Your old settings come back with the kit. In Settings, correct the site
   address. Then open the skins page and check that the new project's skins are
   offered. If the old project's are, tell the new project: the fix is theirs, in
   "One more change" above.
7. Type your mail and service keys in again; the kit leaves some blank.
8. Compare the number of posts and photographs with the old site. Open a few old
   ones. Then point your domain at the new site.

If you take part in the Fediverse, your identity there is your web address. Keep
the same domain and it carries on. With a new domain, followers do not come along
by themselves.

**What is proven.** On 31 December 2026 a small test blog was backed up on this
software and restored into the renamed practice copy above. All posts, pages,
comments and photographs came back, the photographs were served, and there were no
errors. That was a test of the restore code, not of someone pressing the buttons
in a browser, and the blog had four photographs. **NOT CHECKED:** a real, large
site; steps 6 and 7 done by a person; Fediverse settings. Try it on a spare site
first.

## What the licence asks of you

The Smack Public License 2.5 is in `licenses/SNAPSMACK-LICENSE.txt`; read that
rather than this. In short: you may use the software free, for business too.
Running it unchanged, or changing it only for your own site, asks nothing of
you. If you give a changed version to others, or host one for them, then it must
be free and under the same licence, with its complete source public and nothing
done to stop people reading or changing it. You must credit Sean McCormick as
its creator and the AI co-authors by name, and keep that record through every
later fork. You must also keep Thomas, the small hidden teddy bear, findable and
credited to Noah Grey (`licenses/THE-THOMAS-CLAUSE.txt`). You may charge for
hosting, setup or support. You may not charge for the software.

<!-- ===== SNAPSMACK EOF ===== -->
