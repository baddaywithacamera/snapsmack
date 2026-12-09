"""Found Textures client for SNAP SLAPPER.

Use the public search on foundtextures.ca and import matching photos as layers.
"""

# SNAPSMACK_EOF_HEADER
#     # ===== SNAPSMACK EOF =====
# Last non-empty line of this file MUST match the line above.
# Missing or different = truncated/corrupted. Restore before saving.

import datetime
import json
import os
import re
import urllib.parse
import urllib.request

try:
    import requests
except Exception:  # noqa: BLE001
    requests = None

# SECAUDIT 054 chokepoint 1: downloaded texture bytes are validated as a real
# image in an allowed format BEFORE they are cached to disk for the editor to
# decode. FAIL-CLOSED — with the safety module missing, download() refuses.
try:
    import snap_imgsafe
except Exception:  # noqa: BLE001
    snap_imgsafe = None

try:
    import snap_log
    _log = snap_log.get("snap_slapper")
except Exception:  # noqa: BLE001
    import logging
    _log = logging.getLogger("snapsmack.snap_slapper")

PUBLIC_SITE = "https://foundtextures.ca"


def catalogue_source():
    """Return the public source with no site key."""
    return PUBLIC_SITE, ""


def search_url(site_url, query, page):
    params = {"q": query, "format": "json", "page": page}
    return site_url.rstrip("/") + "/?" + urllib.parse.urlencode(params)


def parse_response(payload, site_url):
    """Map public photographs to the texture layer's provenance fields."""
    if not isinstance(payload, dict) or not isinstance(payload.get("photos"), list):
        raise ValueError("Unexpected Found Textures search response")
    retrieved = datetime.datetime.now().strftime("%Y-%m-%d")
    base = site_url.rstrip("/") + "/"
    textures = []
    for photo in payload["photos"]:
        if not isinstance(photo, dict):
            continue
        photo_id = photo.get("id")
        full_path = photo.get("full_url")
        if (type(photo_id) not in (int, str) or not photo_id
                or not isinstance(full_path, str) or not full_path.strip()):
            continue
        defaults = {
            "title": "Texture", "description": "", "thumb_url": full_path,
            "source_page_url": "", "highres_download_url": "",
            "licence": "unknown", "rights_status": "unknown",
        }
        details = {
            key: photo[key] if isinstance(photo.get(key), str) and photo[key].strip() else fallback
            for key, fallback in defaults.items()
        }
        try:
            full_url = urllib.parse.urljoin(base, full_path)
            details["thumb_url"] = urllib.parse.urljoin(base, details["thumb_url"])
            if details["source_page_url"]:
                details["source_page_url"] = urllib.parse.urljoin(base, details["source_page_url"])
        except ValueError:
            continue
        textures.append({
            **details,
            "id": photo_id,
            "full_url": full_url,
            "source_site": site_url,
            "retrieved_at": retrieved,
        })
    return textures, payload.get("next_page")


def provenance(texture):
    """The attribution block stored on an imported texture layer."""
    value = {
        "texture_id": texture.get("id"),
        "title": texture.get("title"),
        "source_url": texture.get("full_url"),
        "source_page_url": texture.get("source_page_url", ""),
        "highres_download_url": texture.get("highres_download_url", ""),
        "source_site": texture.get("source_site"),
        "licence": texture.get("licence", "unknown"),
        "rights_status": texture.get("rights_status", "unknown"),
        "retrieved_at": texture.get("retrieved_at"),
    }
    try:
        import texture_assets
        value["asset_ref"] = texture_assets.reference(value)
    except Exception:  # noqa: BLE001
        pass
    return value


# --- Network ----------------------------------------------------------------
def search_catalog(site_url, query="", page=1, per_page=40, rights="all", timeout=15):
    """Use the site's public search and apply the editor's rights filter."""
    query = (query or "").strip().lstrip("#").strip()
    if not query:
        return [], False
    size = int(per_page)
    start = (max(1, int(page)) - 1) * size
    end = start + size
    matches = []
    remote_page = 1
    while remote_page and len(matches) <= end:
        url = search_url(site_url, query, remote_page)
        with urllib.request.urlopen(url, timeout=timeout) as response:
            payload = json.load(response)
        textures, next_page = parse_response(payload, site_url)
        matches.extend(texture for texture in textures
                       if rights == "all" or texture["rights_status"] == rights)
        if next_page is not None and next_page != remote_page + 1:
            raise ValueError("Unexpected Found Textures search page")
        remote_page = next_page
    return matches[start:end], len(matches) > end


def fetch_bytes(url, api_key=None, timeout=20):
    """GET a media URL (thumbnail / full image / high-res link) and return the
    raw bytes.

    The optional legacy key argument is ignored for every public request.
    Scheme is limited to HTTP and HTTPS.
    """
    del api_key
    scheme = urllib.parse.urlparse(str(url or "")).scheme.lower()
    if scheme not in ("http", "https"):
        raise ValueError(f"Refusing non-web media URL: {url!r}")
    if requests is not None:
        response = requests.get(url, timeout=timeout)
        response.raise_for_status()
        return response.content
    request = urllib.request.Request(url)
    with urllib.request.urlopen(request, timeout=timeout) as resp:
        return resp.read()


def highres_fetch_url(url):
    """Turn a public Google Drive share link into its download endpoint.

    The original share URL is still retained in provenance.  This conversion
    only prevents the downloader from caching Google's HTML viewer as though it
    were a texture image.
    """
    if not url:
        return ""
    match = re.search(r"/file/d/([A-Za-z0-9_-]+)", url)
    if not match:
        match = re.search(r"[?&]id=([A-Za-z0-9_-]+)", url)
    if match and "drive.google.com" in urllib.parse.urlparse(url).netloc.lower():
        return "https://drive.google.com/uc?export=download&id=" + match.group(1)
    return url


def cache_dir():
    try:
        import texture_assets
        directory = texture_assets.files_dir()
    except Exception:  # noqa: BLE001
        directory = os.path.join(os.path.expanduser("~"), "SnapSmack", "textures")
    os.makedirs(directory, exist_ok=True)
    return directory


def download(texture, api_key=None, timeout=30):
    """Download a texture's full image into the local cache; return the path."""
    highres = texture.get("highres_download_url") or ""
    url = highres_fetch_url(highres) if highres else texture.get("full_url")
    if not url:
        raise ValueError("Texture has no image URL")
    source_name = os.path.basename(urllib.parse.urlparse(
        texture.get("full_url") or url).path) or "texture.jpg"
    name = f"ft_{texture.get('id', 'x')}_{source_name}"
    dest = os.path.join(cache_dir(), name)
    if os.path.isfile(dest) and os.path.getsize(dest) > 0:
        try:
            import texture_assets
            texture_assets.register(provenance(texture), dest)
        except Exception:  # noqa: BLE001
            pass
        return dest                                  # already cached
    _log.info("Found Textures download: %s -> %s", url, dest)
    data = fetch_bytes(url, api_key, timeout=timeout)
    # A hostile or compromised server must not be able to park arbitrary bytes
    # in the local cache wearing a .jpg name — the editor decodes this file
    # later. Identify the bytes as a real allowed image or refuse the download.
    if snap_imgsafe is None:
        raise RuntimeError(
            "Texture refused — snap_imgsafe (shared image safety module) is "
            "not available. Reinstall/repair SNAP SLAPPER; downloads are "
            "never cached unguarded.")
    snap_imgsafe.check_bytes(data)   # raises UnsafeImageError on junk
    tmp = dest + ".part"
    with open(tmp, "wb") as handle:
        handle.write(data)
    os.replace(tmp, dest)
    try:
        import texture_assets
        texture_assets.register(provenance(texture), dest)
    except Exception:  # noqa: BLE001
        _log.exception("Could not register texture in the shared library")
    return dest

# ===== SNAPSMACK EOF =====
