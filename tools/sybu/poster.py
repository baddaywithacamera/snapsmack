"""
ft-batch-poster — poster.py
Handles all communication with SnapSmack and Google Drive, plus
image resizing and renaming. Full per-image workflow:

  1. Resize original → 1900×1425 web version with haiku filename
  2. Embed EXIF into web version (in place)
  3. Embed EXIF into temp copy of original for Drive upload
  4. Upload original (EXIF'd) to Google Drive → get share link
  5. POST web version to SnapSmack with Drive link, title, tags, cat, album
"""

# SNAPSMACK_EOF_HEADER
#     # ===== SNAPSMACK EOF =====
# Last non-empty line of this file MUST match the line above.
# Missing or different = truncated/corrupted. Restore before saving.




import os
import re
import shutil
import tempfile
from contextlib import ExitStack
from dataclasses import dataclass, field
from typing import Callable, Dict, List, Optional

import logging

import requests
from bs4 import BeautifulSoup
from PIL import Image as PILImage, ImageFilter, ImageOps

log = logging.getLogger('sybu')

import exif_writer
from manifest_parser import ManifestEntry, normalize_tags

try:
    import snap_site_scope   # X-Snap-Site header (mutual-auth A1, SECAUDIT 054)
except Exception:  # noqa: BLE001
    # tools/_shared may not be on sys.path yet at this point in the file (each
    # tool adds it at a different spot). Find it from here; frozen exes bundle
    # it next to the entry script.
    import os as _sso, sys as _sss
    _d = _sso.path.dirname(_sso.path.abspath(__file__))
    for _up in range(4):
        _cand = _sso.path.join(_d, "_shared")
        if _sso.path.isdir(_cand):
            if _cand not in _sss.path:
                _sss.path.insert(0, _cand)
            break
        _d = _sso.path.dirname(_d)
    try:
        import snap_site_scope
    except Exception:  # noqa: BLE001
        snap_site_scope = None


def _site_scope(site_url):
    return snap_site_scope.header(site_url) if snap_site_scope else {}


# SS-1974: there is deliberately NO built-in picture size here. This file used to
# fall back to 1900 x 1425 when a caller did not say how large the site wants its
# photographs. The rebuilt window never said, so for months every batch was shrunk
# on the owner's computer while the site, the hub and SNAP HQ all said 3840. The
# size is now a required argument: a caller that forgets it stops with an error
# instead of quietly destroying the picture.


def posting_size(*args, **kwargs) -> tuple:
    """The shared rule, used by both the resize and the queue (SS-1974)."""
    import snap_image_size
    return snap_image_size.posting_size(*args, **kwargs)


# ---------------------------------------------------------------------------
# Filename helper
# ---------------------------------------------------------------------------

def haiku_to_filename(title: str, ext: str) -> str:
    """
    Turn a haiku title into a safe Windows filename, preserving spaces and commas.
    e.g. "Red minerals bloom, blue veins trace the ancient skin, time carves out the stone"
         → "Red minerals bloom, blue veins trace the ancient skin, time carves out the stone.jpg"
    """
    invalid = r'\/:*?"<>|'
    clean = ''.join(c for c in title if c not in invalid).strip()
    if not clean:
        clean = 'untitled'
    return f"{clean}{ext}"


# ---------------------------------------------------------------------------
# Data structures
# ---------------------------------------------------------------------------

@dataclass
class PostResult:
    entry:    ManifestEntry
    success:  bool
    message:  str
    web_path:  str  = ''    # path to the saved web version
    drive_url: str  = ''    # Google Drive share link (if uploaded)
    exif_ok:   bool = True  # False if EXIF embedding failed
    post_id:   int  = 0     # canonical snap_posts.id returned by the server
    image_id:  int  = 0     # canonical snap_images.id returned by the server
    sent_size:   tuple = ()  # (width, height) that left this computer
    stored_size: tuple = ()  # (width, height) of the file the site kept, measured from that file
    size_ok:     bool = True # False when the site kept a different size than was sent
    archived_path: str = ''  # where the original went in completed/ (it may be renamed "name (2).jpg")


@dataclass
class SiteData:
    """Category and album name→ID lookups, descriptions, tag list, and title list from the site."""
    categories:      Dict[str, int] = field(default_factory=dict)
    albums:          Dict[str, int] = field(default_factory=dict)
    _cat_display:    Dict[str, str] = field(default_factory=dict)
    _album_display:  Dict[str, str] = field(default_factory=dict)
    cat_descriptions:   Dict[str, str] = field(default_factory=dict)  # lower_name → description
    album_descriptions: Dict[str, str] = field(default_factory=dict)  # lower_name → description
    tags:            List[str]          = field(default_factory=list)  # existing hashtags
    titles:          List[str]          = field(default_factory=list)  # existing post titles
    site_mode:       str                = ''   # 'photoblog' (solo) | 'carousel' (gram); '' = server didn't report
    download_link_required: bool        = False
    download_default_mode: str          = 'per_post'
    image:           Dict               = field(default_factory=dict)  # the site's own photograph size; empty = the site is too old to say


# ---------------------------------------------------------------------------
# SnapSmack client
# ---------------------------------------------------------------------------

class WrongSiteModeError(RuntimeError):
    """Connect hit a site whose mode SYBU can't post to (the server refused 409).
    Carries the site's real mode so the UI can react — e.g. send SMACKTALK users
    to COLD SNAP. NOTE: this is a READ of the refusal; SYBU never changes the mode."""
    def __init__(self, site_mode: str, message: str = ''):
        self.site_mode = (site_mode or '').strip().lower()
        super().__init__(message or f"This site is in '{self.site_mode}' mode.")


class SnapSmackClient:

    def __init__(self, base_url: str, api_key: str = ''):
        self.base_url = base_url.rstrip('/')
        self.session  = requests.Session()
        self.session.headers.update({
            'User-Agent': 'SYBU/1.0',
            'Authorization': f'Bearer {api_key}',
            **_site_scope(self.base_url),
            # Opt into smack-post-solo.php's deterministic AJAX reply path so a
            # successful post returns the literal body "success" (and validation
            # failures return their message) instead of a 302 redirect we can't
            # distinguish from failure. Harmless on the JSON data/audit endpoints.
            'X-Requested-With': 'XMLHttpRequest',
        })
        self._api_key = api_key

    def verify(self) -> None:
        """
        Verify the API key by hitting sybu-data.php.
        Raises RuntimeError if the key is rejected or the server is unreachable.
        """
        resp = self.session.get(
            f"{self.base_url}/sybu-data.php",
            timeout=15,
        )
        if resp.status_code == 401:
            raise RuntimeError("Invalid API key — check Settings and regenerate if needed.")
        if resp.status_code == 403:
            raise RuntimeError("Access denied (403). Check server configuration.")
        if resp.status_code == 409:
            # Wrong-mode refusal from api-auth.php. The body carries the site's
            # real mode (e.g. 'smacktalk'); surface it so the UI can redirect.
            sm = ''
            try:
                sm = str(resp.json().get('site_mode', '') or '').strip().lower()
            except Exception:
                pass
            raise WrongSiteModeError(
                sm,
                (f"This is a {sm.upper()} site. " if sm else "This site's mode ")
                + "SMACK YOUR BATCH UP posts to SOLO (photoblog) and GRAM (carousel) "
                  "sites only.",
            )
        resp.raise_for_status()

    def keepalive(self) -> bool:
        """No-op — API key auth has no session to keep alive. Always returns True."""
        return True

    # ------------------------------------------------------------------
    # Audit / Repair API (smack-audit.php)
    # ------------------------------------------------------------------

    def audit_summary(self) -> dict:
        """Return post counts and duplicate-title stats from smack-audit.php."""
        r = self.session.get(
            f"{self.base_url}/smack-audit.php",
            params={'action': 'summary'},
            timeout=15,
        )
        r.raise_for_status()
        data = r.json()
        if not data.get('ok'):
            raise RuntimeError(data.get('error', 'Audit summary failed'))
        return data

    def audit_list(self) -> list:
        """Return all published posts as a list of dicts (id, title, download_url…)."""
        r = self.session.get(
            f"{self.base_url}/smack-audit.php",
            params={'action': 'list'},
            timeout=(10, 180),  # 10s connect, 3 min read — large sites return 1000+ rows
        )
        r.raise_for_status()
        data = r.json()
        if not data.get('ok'):
            raise RuntimeError(data.get('error', 'Audit list failed'))
        return data.get('posts', [])

    def audit_update_title(self, snap_id: int, new_title: str) -> None:
        """Update the title of a published post."""
        r = self.session.post(
            f"{self.base_url}/smack-audit.php",
            data={'action': 'update_title',
                  'snap_id':   snap_id,
                  'new_title': new_title},
            timeout=15,
        )
        r.raise_for_status()
        data = r.json()
        if not data.get('ok'):
            raise RuntimeError(data.get('error', 'Title update failed'))

    def backfill_update_link(self, snap_id: int, download_url: str) -> None:
        """Write a Drive share URL back to a post via smack-backfill.php."""
        r = self.session.post(
            f'{self.base_url}/smack-backfill.php',
            data={'action': 'update', 'snap_id': snap_id,
                  'download_url': download_url},
            timeout=15,
        )
        r.raise_for_status()
        try:
            data = r.json()
        except Exception:
            raise RuntimeError(
                f'Server returned non-JSON (likely a login redirect). '
                f'Response: {r.text[:200]}'
            )
        if not data.get('ok'):
            raise RuntimeError(data.get('error', 'Drive link update failed'))

    # ------------------------------------------------------------------

    def fetch_site_data(self, allow_legacy_scrape: bool = False) -> SiteData:
        """
        Load categories/albums/tags for the connected site.

        `allow_legacy_scrape` opts into the old HTML-scrape fallback against
        smack-post-solo.php. It defaults to OFF, and that default is the fix for
        a real incident:

        smack-post-solo.php declares itself photoblog-only, and the server used to
        respond to a mode mismatch by silently switching the site to match the
        calling tool. So when sybu-data.php failed for any reason, this function
        quietly scraped the solo page instead — and pressing Connect converted a
        1,076-post GramOfSmack blog into a photo blog. Every gram upload then failed
        409, and because the skin gallery hides gram skins while the mode is wrong,
        the site could not be switched back from the admin at all. It took a signed
        VAX package to recover. (2026-08-06, fauxlaroid.fyi.)

        The server no longer converts a site that has content. This is the client
        half: do not reach for a photoblog endpoint by accident, and never swallow
        the reason the real endpoint failed.
        """
        if not self._api_key:
            raise RuntimeError("No API key configured.")

        data = SiteData()

        # ── Rich metadata from sybu-data.php (categories + descriptions + tags) ──
        try:
            api_resp = self.session.get(
                f"{self.base_url}/sybu-data.php", timeout=15)
            if api_resp.status_code == 200:
                payload = api_resp.json()
                for cat in payload.get('categories', []):
                    key = cat['name'].lower()
                    data.categories[key]        = cat['id']
                    data._cat_display[key]       = cat['name']
                    data.cat_descriptions[key]   = cat.get('description', '')
                for album in payload.get('albums', []):
                    key = album['name'].lower()
                    data.albums[key]              = album['id']
                    data._album_display[key]       = album['name']
                    data.album_descriptions[key]   = album.get('description', '')
                data.tags    = payload.get('tags', [])
                data.titles  = payload.get('titles', [])
                data.site_mode = str(payload.get('site_mode', '') or '').strip().lower()
                policy = payload.get('publishing_policy') or {}
                data.download_link_required = bool(policy.get('download_link_required', False))
                data.download_default_mode = str(
                    policy.get('download_default_mode', 'per_post') or 'per_post')
                image = policy.get('image')
                data.image = dict(image) if isinstance(image, dict) else {}
                return data
            why = f"sybu-data.php returned HTTP {api_resp.status_code}"
        except Exception as e:
            why = f"sybu-data.php failed: {e}"

        # The real endpoint did not answer. Say so — the old code swallowed this
        # and reported an empty site, which looked like "you have no categories"
        # rather than "the fetch broke".
        if not allow_legacy_scrape:
            raise RuntimeError(
                f"Could not load site data — {why}.\n\n"
                "Not falling back to the old smack-post-solo.php scrape: that page is "
                "for photoblog sites, and reaching it from here is what used to convert "
                "a gram site into a photo blog. Check the site URL and API key."
            )

        # ── Legacy fallback: scrape smack-post-solo.php HTML (opt-in only) ──────
        # Only safe on a site that is already a photoblog. Never call this from a
        # GRAMOFSMACK flow.
        url  = f"{self.base_url}/smack-post-solo.php"
        resp = self.session.get(url, timeout=15)
        resp.raise_for_status()
        soup = BeautifulSoup(resp.text, 'html.parser')

        for inp in soup.find_all('input', {'name': 'cat_ids[]'}):
            cat_id = int(inp.get('value', 0))
            span   = inp.find_next_sibling('span') or inp.find_next('span')
            name   = span.get_text(strip=True) if span else f'Category {cat_id}'
            data.categories[name.lower()]      = cat_id
            data._cat_display[name.lower()]     = name

        for inp in soup.find_all('input', {'name': 'album_ids[]'}):
            album_id = int(inp.get('value', 0))
            span     = inp.find_next_sibling('span') or inp.find_next('span')
            name     = span.get_text(strip=True) if span else f'Album {album_id}'
            data.albums[name.lower()]           = album_id
            data._album_display[name.lower()]    = name

        return data

    def stored_size(self, image_id: int) -> tuple:
        """Measure the photograph the site actually kept. () when it cannot be read;
        that is reported as 'not checked', never as a pass."""
        if not image_id:
            return ()
        try:
            reply = self.session.get(f"{self.base_url}/sybu-images.php",
                                     params={'page': 1, 'per': 50}, timeout=30)
            row = next(i for i in reply.json()['images'] if int(i['id']) == int(image_id))
            import io
            from PIL import Image as PILImage
            picture = self.session.get(f"{self.base_url}/{str(row['file']).lstrip('/')}", timeout=120)
            picture.raise_for_status()
            with PILImage.open(io.BytesIO(picture.content)) as img:
                return tuple(img.size)
        except Exception as exc:  # noqa: BLE001 - the post itself succeeded
            log.warning("STORED SIZE NOT CHECKED for image %s: %s", image_id, exc)
            return ()

    def post_image(
        self,
        entry:               ManifestEntry,
        image_folder:        str,
        site_data:           SiteData,
        default_category:    str = '',
        default_album:       str = '',
        default_orientation: str = 'auto',
        drive_service=None,
        drive_folder_id:     str = '',
        copyright_text:      str = '',
        keep_location:       bool = False,
        jpeg_quality:        int = 92,
        image_resize_enabled: bool = True,
        max_pixels: int = 0,
        export_sharpen:      str = 'auto',
        download_link_required: bool = False,
        *,
        max_width_landscape: int,
        max_height_portrait: int,
    ) -> PostResult:
        """
        Full workflow for one image. Returns PostResult — never raises.
        """
        entry.tags = normalize_tags(entry.tags)
        src_path  = os.path.join(image_folder, entry.file)
        ext       = os.path.splitext(entry.file)[1] or '.jpg'
        web_path  = ''
        tmp_drive = ''
        notes     = []

        copyright_str = copyright_text or ''

        try:
            # ── 1. Resize → web version ───────────────────────────────
            web_folder = os.path.join(image_folder, 'web')
            os.makedirs(web_folder, exist_ok=True)

            new_filename = haiku_to_filename(entry.title, ext)
            web_path     = os.path.join(web_folder, new_filename)

            img = ImageOps.exif_transpose(PILImage.open(src_path))
            icc_profile = img.info.get("icc_profile")
            before_size = img.size
            sent_size = posting_size(
                img.width, img.height, max_width_landscape=max_width_landscape,
                max_height_portrait=max_height_portrait,
                image_resize_enabled=image_resize_enabled)
            if max_pixels and sent_size[0] * sent_size[1] > max_pixels:
                return PostResult(entry, False, (
                    f"NOT SENT. {sent_size[0]}x{sent_size[1]} is {sent_size[0] * sent_size[1] / 1e6:.1f} megapixels "
                    f"and this site takes at most {max_pixels / 1e6:.0f}."))
            if sent_size != img.size:
                img = img.resize(sent_size, PILImage.LANCZOS)

            if img.size != before_size:
                img = _sharpened(img, export_sharpen)

            save_quality = max(50, min(100, int(jpeg_quality)))
            save_options = {"quality": save_quality, "optimize": True}
            if icc_profile:
                save_options["icc_profile"] = icc_profile

            # ── 2. Build EXIF and embed during save (single step, reliable) ──
            exif_ok = True
            try:
                exif_bytes = exif_writer.build_exif_bytes(entry.title, entry.tags, copyright_str, source=src_path,
                                                          keep_location=keep_location)
                img.save(web_path, exif=exif_bytes, **save_options)
            except Exception as e:
                exif_ok = False
                notes.insert(0, f"⚠ EXIF FAILED: {e}")
                img.save(web_path, **save_options)  # save without EXIF as fallback

            # ── 3. Upload original to Google Drive ────────────────────
            drive_url = ''
            if drive_service is not None:
                try:
                    # Embed EXIF into a temp copy of the original for Drive
                    try:
                        tmp_drive = exif_writer.embed(src_path, entry.title, entry.tags, copyright_text=copyright_str,
                                                      keep_location=keep_location)
                        upload_src = tmp_drive
                    except Exception as e:
                        upload_src = src_path
                        notes.append(f"EXIF skipped on Drive copy: {e}")
                        if not keep_location:
                            import snap_location
                            upload_src = snap_location.without_location(src_path)
                            if upload_src != src_path:
                                tmp_drive = upload_src

                    import drive as drive_module
                    drive_url = drive_module.upload(
                        service=drive_service,
                        file_path=upload_src,
                        filename=new_filename,
                        folder_id=drive_folder_id or None,
                    )
                except Exception as e:
                    notes.append(f"Drive upload failed: {e}")
                finally:
                    if tmp_drive and os.path.isfile(tmp_drive):
                        try:
                            os.unlink(tmp_drive)
                        except OSError:
                            pass

            # A required-download site must never receive the web post when its
            # original did not make it to Drive.  This catches expired tokens,
            # revoked access, folder failures, and other mid-batch failures—not
            # merely the obvious "Drive is not connected" UI state.
            if download_link_required and not drive_url:
                detail = notes[-1] if notes else "Google Drive is not connected"
                raise RuntimeError(
                    "Post blocked: this site requires a Drive download link, but "
                    f"the Drive upload did not succeed. {detail}")

            # ── 4. Resolve category and album IDs ─────────────────────
            cat_name   = entry.category or default_category
            album_name = entry.album    or default_album

            cat_id   = site_data.categories.get(cat_name.lower())   if cat_name   else None
            album_id = site_data.albums.get(album_name.lower())     if album_name else None

            if cat_name and cat_id is None:
                notes.append(f"category \"{cat_name}\" not matched")
            if album_name and album_id is None:
                notes.append(f"album \"{album_name}\" not matched")
            log.info("POST %s — category=%r(id=%s) album=%r(id=%s)",
                     entry.file, cat_name, cat_id, album_name, album_id)

            # ── 5. POST to SnapSmack ──────────────────────────────────
            orient = entry.orientation if entry.orientation != 'auto' else default_orientation

            # Merge colour hex codes into hashtags so they become searchable tags
            post_tags = entry.tags
            if entry.colors:
                hex_tags = ' '.join(entry.colors.split())
                if hex_tags:
                    post_tags = f"{post_tags} {hex_tags}" if post_tags else hex_tags

            # Caption alone becomes the post description. Copyright belongs only in image metadata.
            _caption = (getattr(entry, 'caption', '') or '').strip()
            post_desc = _caption

            form_data: Dict[str, str] = {
                'title':                entry.title,
                'tags':                 post_tags,
                'img_status':           'published',
                'desc':                 post_desc,
                'alt':                  (getattr(entry, 'alt', '') or '').strip(),  # accessibility ALT → img_alt
                'color_mode':           (getattr(entry, 'color_mode', '') or '').strip(),  # color|bw classification → img_color_mode

                'allow_download':       '1' if drive_url else '0',
                'download_url':         drive_url,
                'orientation_override': orient,
                'source_file':          entry.file,   # original filename — stored in img_source_file
                'img_ai_colors':        entry.colors, # space-separated hex codes from Gemini
                'want_ids':             '1',          # success:<post_id>:<image_id>
            }
            # Scheduled post: the site stores img_date and keeps the photo hidden
            # (and unfederated) until then. No value = the site's now.
            _publish_at = (getattr(entry, 'publish_at', '') or '').strip()
            if _publish_at:
                form_data['img_date'] = _publish_at
            if cat_id is not None:
                form_data['cat_ids[]'] = str(cat_id)
            if album_id is not None:
                form_data['album_ids[]'] = str(album_id)

            with ExitStack() as stack:
                img_f = stack.enter_context(open(web_path, 'rb'))
                files = {'img_file': (new_filename, img_f, _mime(new_filename))}
                try:
                    import snap_thumbs

                    directory = stack.enter_context(tempfile.TemporaryDirectory(prefix='sybu-solo-thumbs-'))
                    thumbs = snap_thumbs.generate_thumbs(
                        web_path, thumb_dir=directory, include_medium=True, preserve_format=True,
                    ) or {}
                    for key, field in (('sq_path', 'solo_thumb_square'),
                                       ('asp_path', 'solo_thumb_aspect'),
                                       ('med_path', 'solo_thumb_medium')):
                        path = thumbs.get(key)
                        if path:
                            handle = stack.enter_context(open(path, 'rb'))
                            files[field] = (os.path.basename(path), handle, _mime(path))
                except Exception:
                    log.warning('Could not prepare all Solo thumbnails. The site fills missing sizes.',
                                exc_info=True)
                url = f"{self.base_url}/smack-post-solo.php"
                resp = self.session.post(url, data=form_data, files=files, timeout=120)
                too_large = resp.status_code == 413 or (
                    resp.status_code == 422 and resp.text.startswith('No photograph arrived. This server accepts files up to ')
                )
                # These responses mean the request never reached image storage.
                if len(files) > 1 and too_large:
                    img_f.seek(0)
                    resp = self.session.post(
                        url, data=form_data, files={'img_file': files['img_file']}, timeout=120,
                    )
            if resp.status_code == 422:
                # SS-1977: the site says why it refused the photograph. Show that, not
                # "422 Client Error".
                reason = _server_reason((resp.text or '').strip())
                log.error("POST REFUSED %s — %s", entry.file, reason)
                return PostResult(
                    entry, False, f"Not posted — {reason}",
                    web_path=web_path, drive_url=drive_url, exif_ok=exif_ok,
                )
            resp.raise_for_status()

            # ── 6. VERIFY the server actually created the post ────────────
            # HTTP 200 is NOT proof: smack-post-solo.php returns 200 when it
            # re-renders the form on a validation failure (e.g. download-link
            # -required for a published post with no Drive URL), or when a
            # session lapse serves a login page. Treat ONLY an explicit
            # confirmation as success — the literal body "success" (our XHR
            # path) or a redirect carrying msg=TRANSMISSION_LIVE (older servers).
            # Without this, failed posts were silently counted as posted and
            # then marked done in recovery, so they could never be retried.
            body = (resp.text or '').strip()
            confirmed = (
                body == 'success'
                or body.startswith('success:')
                or 'TRANSMISSION_LIVE' in resp.url
                or 'TRANSMISSION_LIVE' in body
            )
            if not confirmed:
                reason = _server_reason(body)
                log.error("POST UNCONFIRMED %s — %s", entry.file, reason)
                return PostResult(
                    entry, False,
                    f"Not posted — server did not confirm ({reason})",
                    web_path=web_path, drive_url=drive_url, exif_ok=exif_ok,
                )

            msg = "Posted"
            if drive_url:
                msg += " + Drive"
            if notes:
                msg += f" ({'; '.join(notes)})"

            log.info("POST OK %s — %s (drive=%s)", entry.file, msg, bool(drive_url))
            post_id = image_id = 0
            if body.startswith('success:'):
                parts = body.split(':')
                try:
                    post_id = int(parts[1]) if len(parts) > 1 else 0
                    image_id = int(parts[2]) if len(parts) > 2 else 0
                except ValueError:
                    post_id = image_id = 0
            if post_id:
                try:
                    import library_bridge
                    library_bridge.record_post_success(
                        self.base_url, web_path, entry, post_id,
                        site_mode='photoblog', post_type='solo',
                        session=self.session)
                except Exception as exc:
                    log.warning("SHARED LIBRARY WRITE FAILED %s: %s", entry.file, exc)
            stored_size = self.stored_size(image_id)
            size_ok = not stored_size or tuple(stored_size) == tuple(sent_size)
            if not size_ok:
                msg = (f"THE SITE STORED IT AT {stored_size[0]}x{stored_size[1]}, NOT THE "
                       f"{sent_size[0]}x{sent_size[1]} THAT WAS SENT. {msg}")
                log.error("STORED SIZE DIFFERS %s: sent %s stored %s", entry.file, sent_size, stored_size)
            return PostResult(entry, True, msg, web_path=web_path, drive_url=drive_url,
                              exif_ok=exif_ok, post_id=post_id, image_id=image_id,
                              sent_size=tuple(sent_size), stored_size=tuple(stored_size),
                              size_ok=size_ok)

        except requests.RequestException as e:
            log.error("POST NETWORK ERROR %s: %s", entry.file, e)
            return PostResult(entry, False, f"Network error: {e}", web_path=web_path)
        except Exception as e:
            log.error("POST ERROR %s: %s", entry.file, e)
            return PostResult(entry, False, str(e), web_path=web_path)


# ---------------------------------------------------------------------------
# Batch runner (background thread)
# ---------------------------------------------------------------------------

def run_batch(
    client:              SnapSmackClient,
    entries:             List[ManifestEntry],
    image_folder:        str,
    site_data:           SiteData,
    default_category:    str,
    default_album:       str,
    default_orientation: str = 'auto',
    on_progress:         Callable[[int, int, PostResult], None] = None,
    drive_service=None,
    drive_folder_id:     str = '',
    copyright_text:      str = '',
    keep_location:       bool = False,
    jpeg_quality:        int = 92,
    image_resize_enabled: bool = True,
    max_pixels: int = 0,
    export_sharpen:      str = 'auto',
    download_link_required: bool = False,
    cancel_event=None,
    completed_dir:       str = '',
    *,
    max_width_landscape: int,
    max_height_portrait: int,
) -> List[PostResult]:
    results = []
    total   = len(entries)

    for i, entry in enumerate(entries, start=1):
        # Stop cleanly between images if the user hit Cancel. Already-posted
        # items are kept; the rest are simply not attempted.
        if cancel_event is not None and cancel_event.is_set():
            break
        result = client.post_image(
            entry=entry,
            image_folder=image_folder,
            site_data=site_data,
            default_category=default_category,
            default_album=default_album,
            default_orientation=default_orientation,
            drive_service=drive_service,
            drive_folder_id=drive_folder_id,
            copyright_text=copyright_text,
            keep_location=keep_location,
            max_width_landscape=max_width_landscape,
            max_height_portrait=max_height_portrait,
            jpeg_quality=jpeg_quality,
            image_resize_enabled=image_resize_enabled,
            max_pixels=max_pixels,
            export_sharpen=export_sharpen,
            download_link_required=download_link_required,
        )
        _archive_success(result, image_folder, completed_dir)
        results.append(result)
        on_progress(i, total, result)

    return results


# ---------------------------------------------------------------------------
# Live GRAM posting (GRAMOFSMACK single grams to carousel sites)
# ---------------------------------------------------------------------------
# Self-contained so SYBU needs NO offline (sumna_*) modules. Each entry is
# posted as its own post_type='single' gram via the three-across API
# (api.php?route=threeacross/gram/*): upload the image, then create the post.
# Ported from ColdSnap's proven contract; image controls use the DraftImage
# defaults (crop 'fit', 100%, no border, centred focus, single/no-split).

class GramConnection:
    """Disposable Bearer session for the gram API — kept SEPARATE from the main
    SnapSmackClient session so CANCEL can close it mid-upload (see _abort_conn)
    without tearing down the live client."""

    def __init__(self, base_url: str, api_key: str = '', api_path: str = '/api.php'):
        self.base_url = base_url.rstrip('/')
        self.api_path = api_path
        self.api_key  = api_key
        self.session  = requests.Session()
        self.session.headers.update({
            'User-Agent':     'SYBU/1.0',
            'Authorization':  f'Bearer {api_key}',
            **_site_scope(self.base_url),
            'X-Requested-With': 'XMLHttpRequest',
        })

    def _api(self, route: str) -> str:
        return f"{self.base_url}{self.api_path}?route={route}"


def _resp_msg(r, default: str) -> str:
    """Surface the server's JSON 'message' (consent gate / rate limit / scope)."""
    try:
        m = (r.json() or {}).get('message')
        if m:
            return str(m)
    except Exception:
        pass
    return default


def _gram_upload(conn: 'GramConnection', local_path: str, name: str = '') -> dict:
    """Upload one image to threeacross/gram/upload. Returns the server dict
    (path, thumbnail paths, width, height). Raises on upload failure."""
    with ExitStack() as stack:
        fh = stack.enter_context(open(local_path, 'rb'))
        files = {'image': (name or os.path.basename(local_path), fh, _mime(local_path))}
        try:
            import snap_thumbs
            directory = stack.enter_context(tempfile.TemporaryDirectory(prefix='sybu-gram-thumbs-'))
            thumbnails = snap_thumbs.generate_thumbs(local_path, thumb_dir=directory, include_medium=True)
            if thumbnails:
                for key, field in (('sq_path', 'thumb_square'), ('asp_path', 'thumb_aspect'), ('med_path', 'thumb_medium')):
                    path = thumbnails[key]
                    handle = stack.enter_context(open(path, 'rb'))
                    files[field] = (os.path.basename(path), handle, 'image/jpeg')
        except Exception:
            log.warning('Could not prepare all gram thumbnails on the desktop. The site fills any missing sizes.', exc_info=True)
        r = conn.session.post(conn._api('threeacross/gram/upload'), files=files, timeout=120)
    if r.status_code in (401, 403, 429):
        raise RuntimeError(_resp_msg(r, 'Image upload rejected (key scope / consent / rate limit).'))
    r.raise_for_status()
    data = r.json()
    if data.get('status') != 'ok' or not data.get('path'):
        raise RuntimeError(data.get('error', 'upload failed (no path returned)'))
    return data


def see_through(image) -> bool:
    """Whether any of it can be clear. Pillow 10.0, the oldest allowed, can't say."""
    palette = getattr(image, 'palette', None)
    return (image.mode in ('LA', 'La', 'PA', 'RGBA', 'RGBa') or 'transparency' in image.info
            or image.mode == 'P' and palette is not None and palette.mode.endswith('A'))


def _sharpened(img, choice: str):
    """A photograph that was just made smaller, sharpened as its site asks: off,
    low, medium, or auto, which is low. See-through areas are not touched."""
    mask = {'auto': (1.0, 70, 3), 'low': (1.0, 70, 3), 'medium': (1.4, 120, 2)}.get(
        str(choice or 'auto').strip().lower())
    if not mask:
        return img
    alpha = img.getchannel('A') if img.mode in ('RGBA', 'LA') else None
    out = img.filter(ImageFilter.UnsharpMask(*mask))
    if alpha is not None:
        out.putalpha(alpha)
    return out


def _exif_for(blob: bytes, size: tuple) -> bytes:
    """The photograph's own EXIF, with the width and height of the smaller file
    and without the small preview of the large one."""
    try:
        import piexif
        data = piexif.load(blob)
        data['Exif'][piexif.ExifIFD.PixelXDimension], data['Exif'][piexif.ExifIFD.PixelYDimension] = size
        data['1st'], data['thumbnail'] = {}, None
        return piexif.dump(data)
    except Exception:  # noqa: BLE001 - a camera can write EXIF that piexif cannot
        return blob


def _gram_file(path: str, size: dict) -> str:
    """`path` when the site takes it whole, otherwise a temporary copy at the
    site's size and quality, with the photograph's camera data and colours.

    A gram is stored exactly as it is sent, and anything over the site's
    megapixel limit is refused. SYBU used to send the original and say "the site
    sizes grams", so a large photograph never posted (SS-1974)."""
    rule = {k: size[k] for k in ('max_width_landscape', 'max_height_portrait', 'image_resize_enabled') if k in size}
    with PILImage.open(path) as photo:
        turned = photo.getexif().get(274, 1) in (5, 6, 7, 8)
        width, height = photo.size[::-1] if turned else photo.size
        sent = posting_size(width, height, **rule)
        most = size.get('max_pixels') or 0
        if most and sent[0] * sent[1] > most:
            raise RuntimeError(f"NOT SENT. {sent[0]}x{sent[1]} is {sent[0] * sent[1] / 1e6:.1f} megapixels "
                               f"and this site takes at most {most / 1e6:.0f}.")
        if sent == (width, height):
            return path
        # WebP stays WebP, and a see-through PNG stays a PNG. A plain PNG becomes
        # a JPEG, as in COLD SNAP, and the queue says so.
        clear = see_through(photo)
        kind = 'WEBP' if photo.format == 'WEBP' else 'PNG' if clear else 'JPEG'
        mode = 'RGBA' if clear and kind != 'JPEG' else 'L' if photo.mode == 'L' else 'RGB'
        # The camera's turn tag is left as it was, and so are the pixels.
        small = photo if photo.mode == mode else photo.convert(mode)
        small = _sharpened(small.resize(sent[::-1] if turned else sent, PILImage.LANCZOS), size.get('export_sharpen'))
        keep = {k: photo.info[k] for k in ('exif', 'icc_profile') if photo.info.get(k)}
        if 'exif' in keep:
            keep['exif'] = _exif_for(keep['exif'], small.size)
        if kind != 'PNG':
            keep['quality'] = max(50, min(100, int(size.get('jpeg_quality') or 92)))
        if kind != 'WEBP':
            keep['optimize'] = True
        handle, copy = tempfile.mkstemp(prefix='gram_', suffix={'JPEG': '.jpg', 'PNG': '.png', 'WEBP': '.webp'}[kind])
        os.close(handle)
        try:
            small.save(copy, kind, **keep)
        except Exception:
            os.unlink(copy)
            raise
        return copy


def post_gram(conn: 'GramConnection', entry: ManifestEntry, image_folder: str,
              drive_service=None, drive_folder_id: str = '',
              download_link_required: bool = False,
              keep_location: bool = False, image_size: dict = None) -> PostResult:
    """Post one POST-tab entry as its own single gram. Never raises — always
    returns a PostResult (same shape the solo path returns, so _poll_queue reads
    .entry / .success / .exif_ok / .message with no shim)."""
    entry.tags = normalize_tags(entry.tags)
    local_path = os.path.join(image_folder, entry.file)
    if not os.path.isfile(local_path):
        return PostResult(entry, False, f"image not found: {local_path}")
    send_path = drive_path = local_path
    made = set()
    try:
        # The place saved in a photograph goes out only when the owner ticked
        # that for this site. The file on this computer is never changed.
        if not keep_location:
            import snap_location
            drive_path = send_path = snap_location.without_location(local_path)
            made.add(send_path)
        # Google Drive keeps the full-size photograph; the site gets its own size.
        if image_size:
            send_path = _gram_file(send_path, image_size)
            made.add(send_path)
        drive_url = ''
        if drive_service is not None:
            try:
                import drive as drive_module
                drive_url = drive_module.upload(
                    service=drive_service, file_path=drive_path,
                    filename=os.path.basename(local_path),
                    folder_id=drive_folder_id or None)
            except Exception as exc:
                if download_link_required:
                    return PostResult(
                        entry, False,
                        "Post blocked: this site requires a Drive download link, "
                        f"but the Drive upload failed: {exc}")
        if download_link_required and not drive_url:
            return PostResult(
                entry, False,
                "Post blocked: this site requires a Drive download link, but "
                "Google Drive is not connected.")

        # A cleaned copy has a temporary name; the site is given the real one.
        name = os.path.splitext(os.path.basename(local_path))[0] + os.path.splitext(send_path)[1]
        up = (_gram_upload(conn, local_path) if send_path == local_path
              else _gram_upload(conn, send_path, name))
        with PILImage.open(send_path) as sent:
            sent_size = sent.size
        # The site measures the file it kept and says so in its answer.
        stored_size = (int(up.get('width') or 0), int(up.get('height') or 0))
        controls = {
            'path':         up.get('path', ''),
            'thumb_square': up.get('thumb_square', ''),
            'thumb_aspect': up.get('thumb_aspect', ''),
            'width':  int(up.get('width', 0) or 0),
            'height': int(up.get('height', 0) or 0),
            'crop_mode': 'fit', 'size_pct': 100,
            'border_px': 0, 'border_color': '#000000', 'bg_color': '#ffffff',
            'shadow': 0, 'focus_x': 50, 'focus_y': 50, 'zoom': 100,
            'is_cover': False, 'sort_position': 0, 'split': False,
            'alt': (getattr(entry, 'alt', '') or '').strip(),  # accessibility ALT → img_alt
            'color_mode': (getattr(entry, 'color_mode', '') or '').strip(),  # color|bw → img_color_mode
        }
        _caption = (getattr(entry, 'caption', '') or '').strip()
        payload = {
            'title':          entry.title or '',
            'body':           _caption,
            # Scheduled gram: written to the post's created_at, which the feed and
            # the fediverse sweep both wait for. None = the site's now.
            'post_date':      (getattr(entry, 'publish_at', '') or '').strip() or None,
            'status':         'published',
            'post_type':      'single',
            'panorama_rows':  1,
            'allow_comments': 1,
            'allow_download': 1 if drive_url else 0,
            'download_url':   drive_url,
            'images':         [controls],
            'tags':           [t.lstrip('#') for t in entry.tags.split()],
        }
        r = conn.session.post(conn._api('threeacross/gram/post'), json=payload, timeout=120)
        if r.status_code in (401, 403, 429):
            return PostResult(entry, False, _resp_msg(r, 'Post create rejected (key scope / consent / rate limit).'))
        if r.status_code >= 400:
            # The server returns the REAL reason as JSON {"message": "Gram post
            # failed: ..."} even on a 500 — surface it instead of a bare status
            # line, so a failed batch says WHY (a DB/schema error, a missing
            # column, etc.), not just "500 Server Error".
            return PostResult(entry, False, _resp_msg(r, f'Server error (HTTP {r.status_code}).'))
        data = r.json()
    except requests.RequestException as e:
        log.error("GRAM NETWORK ERROR %s: %s", entry.file, e)
        return PostResult(entry, False, f"Network error: {e}")
    except Exception as e:
        log.error("GRAM ERROR %s: %s", entry.file, e)
        return PostResult(entry, False, str(e))
    finally:
        for copy in made - {local_path}:
            try:
                os.unlink(copy)
            except OSError:
                pass

    post_id   = int(data.get('post_id') or 0)
    split_ids = [int(x) for x in (data.get('split_post_ids') or [])]
    if data.get('status') != 'ok' or (not post_id and not split_ids):
        return PostResult(entry, False, data.get('error', 'server did not confirm the post'))
    log.info("GRAM OK %s — post_id=%s", entry.file, post_id or (split_ids[0] if split_ids else 0))
    canonical_id = post_id or (split_ids[0] if split_ids else 0)
    if canonical_id:
        try:
            import library_bridge
            library_bridge.record_post_success(
                conn.base_url, local_path, entry, canonical_id,
                site_mode='carousel', post_type='single',
                session=conn.session)
        except Exception as exc:
            log.warning("SHARED LIBRARY WRITE FAILED %s: %s", entry.file, exc)
    size_ok, said = True, 'Posted (gram)'
    if all(stored_size) and stored_size != sent_size:
        size_ok = False
        said = (f"THE SITE STORED IT AT {stored_size[0]}x{stored_size[1]}, NOT THE "
                f"{sent_size[0]}x{sent_size[1]} THAT WAS SENT. {said}")
    return PostResult(entry, True, said, post_id=canonical_id, sent_size=sent_size,
                      stored_size=stored_size if all(stored_size) else (), size_ok=size_ok)


def run_gram_batch(
    conn:         'GramConnection',
    entries:      List[ManifestEntry],
    image_folder: str,
    on_progress:  Callable[[int, int, PostResult], None] = None,
    drive_service=None,
    drive_folder_id: str = '',
    download_link_required: bool = False,
    cancel_event=None,
    completed_dir: str = '',
    keep_location: bool = False,
    image_size: dict = None,
) -> List[PostResult]:
    """Gram counterpart of run_batch — post each selected entry as its own single
    gram to a GRAMOFSMACK (carousel) site. Same enriched batch table (Gemini
    caption + tags already on the entry), different destination. Returns a list
    of PostResult; never raises."""
    results = []
    total   = len(entries)
    for i, entry in enumerate(entries, start=1):
        if cancel_event is not None and cancel_event.is_set():
            break
        result = post_gram(
            conn, entry, image_folder,
            drive_service=drive_service,
            drive_folder_id=drive_folder_id,
            download_link_required=download_link_required,
            keep_location=keep_location, image_size=image_size)
        _archive_success(result, image_folder, completed_dir)
        results.append(result)
        if on_progress is not None:
            on_progress(i, total, result)
    return results


# ---------------------------------------------------------------------------
# Helpers
# ---------------------------------------------------------------------------

def _archive_success(result: PostResult, image_folder: str, completed_dir: str) -> str:
    """Move a confirmed upload into the managed sibling `completed` folder.

    Never overwrites an existing file. Posting remains successful if the local
    move fails, but the row is marked as a warning with the exact reason.
    """
    if not result.success or not completed_dir:
        return ''
    source = result.entry.file
    if not os.path.isabs(source):
        source = os.path.join(image_folder, source)
    source = os.path.abspath(source)
    root = os.path.abspath(image_folder)
    try:
        if os.path.commonpath([source, root]) != root or not os.path.isfile(source):
            raise OSError('source image is not inside the upload folder')
        os.makedirs(completed_dir, exist_ok=True)
        stem, ext = os.path.splitext(os.path.basename(source))
        target = os.path.join(completed_dir, stem + ext)
        number = 2
        while os.path.exists(target):
            target = os.path.join(completed_dir, f'{stem} ({number}){ext}')
            number += 1
        shutil.move(source, target)
        result.message += ' + moved to completed'
        result.archived_path = target
        return target
    except Exception as exc:
        result.exif_ok = False
        result.message += f' (posted, but could not move to completed: {exc})'
        log.warning('POSTED BUT ARCHIVE FAILED %s: %s', source, exc)
        return ''


def _server_reason(body: str) -> str:
    """Best-effort short, human reason from a non-confirming server response."""
    if not body:
        return "empty response"
    low = body.lower()
    if 'download url is required' in low:
        return "site requires a download link for published posts, but no Drive URL was set"
    if 'initialize new transmission' in low or '<form' in low:
        return "validation failed — server re-rendered the post form"
    if any(w in low for w in ('login', 'password', 'sign in', 'unauthorized')):
        return "session/login page returned — API key may be invalid or expired"
    text = re.sub(r'<[^>]+>', ' ', body)
    text = re.sub(r'\s+', ' ', text).strip()
    return (text[:160] + '…') if len(text) > 160 else (text or "unrecognised response")


def _mime(path: str) -> str:
    ext = os.path.splitext(path)[1].lower()
    return {
        '.jpg':  'image/jpeg',
        '.jpeg': 'image/jpeg',
        '.png':  'image/png',
        '.gif':  'image/gif',
        '.webp': 'image/webp',
    }.get(ext, 'image/jpeg')
# ===== SNAPSMACK EOF =====
