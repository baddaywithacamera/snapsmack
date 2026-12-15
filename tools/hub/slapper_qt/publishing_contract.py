"""Local-only SnapSmack blog-copy preparation contract.

Preparation is local. The publishing worker obtains the selected site's policy
before calling it and records its source in the sidecar manifest.
"""

from datetime import datetime, timezone
import json
import os
from urllib.parse import urlsplit

from PIL import Image
import requests

import photo_manager
import slapper_provenance
import snap_connections
import snap_creds
import snap_home
import snap_image_size
import snap_site_scope
import snap_site_settings
from . import prefs, smackthemup_publish


CONTRACT_VERSION = 1


def _policy_path(site):
    return os.path.join(snap_home.config_dir("slapper"),
                        "image-policy-" + snap_home.site_key(site) + ".json")


def fetch_site_policy(profile, mode):
    """Read settings from the chosen site, with its own scoped credential."""
    site = profile["site_url"].rstrip("/")
    image = None
    try:
        if mode == "smackthemup":
            key = snap_creds.get_site(site, "api_key_smackthemup_publish", "")
            result = smackthemup_publish.capabilities(site, key) if key else {}
        else:
            url = urlsplit(site)
            connection = snap_connections.resolve(site, "sybu") if url.scheme == "https" else None
            result = {}
            if connection and connection["api_key"]:
                response = requests.get(
                    site + "/sybu-data.php", timeout=8, allow_redirects=False,
                    headers={"Authorization": "Bearer " + connection["api_key"],
                             **snap_site_scope.header(site)})
                if response.status_code == 200:
                    result = response.json()
        image = (result.get("publishing_policy") or {}).get("image")
    except (requests.RequestException, ValueError, AttributeError, smackthemup_publish.PublishError):
        pass
    path = _policy_path(site)
    if snap_image_size.from_site(image):
        report = {"image": image, "saved_on": datetime.now(timezone.utc).date().isoformat(),
                  "site_url": site}
        try:
            photo_manager.atomic_json(path, report)
        except OSError:
            pass
        return report, "Read from the site"
    try:
        with open(path, encoding="utf-8") as handle:
            report = json.load(handle)
        if report.get("site_url") == site and snap_image_size.from_site(report.get("image")):
            return report, f"Last reported by the site on {report['saved_on']}"
    except (OSError, ValueError, AttributeError, KeyError):
        pass
    return {}, "The site has not reported settings. Full size and local export quality."


def suggested_stem(document):
    """Human filename suggestion, without project or image extensions."""
    remembered = str(getattr(document, "output_title", "") or "").strip()
    if remembered:
        return remembered
    naming_path = (getattr(document, "project_path", "") or
                   getattr(document, "recorded_source_path", "") or
                   document.source_path)
    stem = os.path.splitext(os.path.basename(naming_path))[0]
    # A project may have been named from an image as ``title.tif.slapper``.
    # Do not offer the user a misleading ``title.tif.jpg`` blog filename.
    nested, extension = os.path.splitext(stem)
    if extension.lower() in {".jpg", ".jpeg", ".png", ".tif", ".tiff",
                             ".webp", ".bmp", ".raw", ".dng", ".cr2",
                             ".cr3", ".nef", ".orf", ".arw", ".rw2"}:
        stem = nested
    return stem or "blog-copy"


def safe_filename_stem(value):
    """Keep a human title while excluding Windows path/control characters."""
    stem = "".join("_" if char in '<>:"/\\|?*' or ord(char) < 32 else char
                   for char in str(value or "")).strip().rstrip(". ")
    if not stem:
        raise ValueError("Enter a filename for the blog copy.")
    return stem


def profile_policy(profile, report=None):
    extras = dict(profile.get("extras") or {})
    capabilities = dict(extras.get("capabilities") or {})
    # The machine-local workflow belongs to SNAP HQ's shared site settings.
    # SYBU already consumes this contract; SNAP SLAPPER must not look only for
    # obsolete profile extras and incorrectly report the same blog unconfigured.
    handoff = snap_site_settings.handoff_paths(
        profile.get("site_url", ""), create=False)
    staging = (handoff.get("upload") or
               extras.get("local_uploads_dir") or
               extras.get("slapper_staging_dir") or "").strip()
    image_policy = snap_image_size.from_site((report or {}).get("image"))
    size_policy = image_policy["size"] if image_policy else {
        "max_width_landscape": 0, "max_height_portrait": 0, "image_resize_enabled": False}
    settings = prefs.load()
    quality = (image_policy["quality"] if image_policy else None) or int(settings["export_quality"])
    extension = str(capabilities.get("preferred_extension") or
                    extras.get("preferred_extension") or ".jpg").lower()
    if extension not in {".jpg", ".jpeg", ".png", ".webp"}:
        raise ValueError(f"The blog profile requests an unsupported format: {extension}")
    contract = int(capabilities.get("contract_version") or
                   extras.get("contract_version") or CONTRACT_VERSION)
    if contract != CONTRACT_VERSION:
        raise ValueError(
            f"CMS/tool version mismatch: profile contract {contract}, "
            f"SNAP SLAPPER supports {CONTRACT_VERSION}.")
    return {
        "contract_version": contract,
        "staging_dir": os.path.abspath(staging) if staging else "",
        "completed_dir": os.path.abspath(handoff.get("completed", ""))
        if handoff.get("completed") else "",
        "size_policy": size_policy,
        "max_pixels": image_policy["max_pixels"] if image_policy else 0,
        "quality": quality,
        "extension": extension,
        "strip_gps": bool(settings["strip_gps"]),
        "colour_space": str(capabilities.get("colour_space") or "sRGB"),
    }


def describe(profile):
    policy = profile_policy(profile)
    return (
        f"Blog: {profile.get('name') or profile.get('site_url')}\n"
        f"Upload folder: {policy['staging_dir'] or '(not configured in SNAP HQ)'}\n"
        f"Completed folder: {policy['completed_dir'] or '(not configured in SNAP HQ)'}\n"
        f"Format: {policy['extension'].lstrip('.').upper()}\n"
        f"Colour: {policy['colour_space']}\n"
        f"Metadata: preserve embedded metadata; GPS "
        f"{'removed' if policy['strip_gps'] else 'preserved'}")


def copy_summary(manifest):
    source = " × ".join(map(str, manifest.get("source_dimensions") or []))
    sent = " × ".join(map(str, manifest.get("dimensions") or []))
    quality = f", quality {manifest['quality']}" if manifest.get("format") in {"JPEG", "WEBP"} else ""
    return f"{source} → {sent} px{quality}. {manifest.get('policy_source', '')}".strip()


def stage_preview(preview, manifest, folder):
    target = photo_manager.unique_path(os.path.join(folder, os.path.basename(preview)))
    sidecar = target + ".snapstage.json"
    updated = dict(manifest, derivative_name=os.path.basename(target))
    photo_manager.atomic_json(sidecar, updated)
    try:
        photo_manager.atomic_copy(preview, target)
    except OSError:
        os.unlink(sidecar)
        raise
    return target


def prepare(document, profile, copyright_text="", destination_override="",
            filename_stem="", report=None, policy_source="Local export settings"):
    policy = profile_policy(profile, report)
    destination = os.path.abspath(destination_override) if destination_override else policy["staging_dir"]
    if not destination:
        raise ValueError("This blog has no local uploads folder. Configure it in THE HUB first.")
    if not os.path.isdir(destination):
        raise ValueError(f"The local uploads folder is unavailable: {destination}")
    if not os.access(destination, os.W_OK):
        raise ValueError(f"The local uploads folder is read-only: {destination}")
    # Resize the finished edit. Capping the input render would shrink crops
    # twice and give a different result from the same photograph posted as-is.
    image = document.render()
    source_size = image.size
    sent_size = snap_image_size.posting_size(*source_size, **policy["size_policy"])
    if snap_image_size.too_big(sent_size, policy["max_pixels"]):
        raise ValueError(f"The site accepts up to {policy['max_pixels'] / 1e6:g} megapixels "
                         f"and this copy would be {sent_size[0]} × {sent_size[1]} px.")
    if sent_size != source_size:
        image = image.resize(sent_size, Image.Resampling.LANCZOS)
    stem = safe_filename_stem(filename_stem) if filename_stem else \
        safe_filename_stem(suggested_stem(document) + "_blog")
    target = photo_manager.unique_path(
        os.path.join(destination, stem + policy["extension"]))
    temporary = target + ".preparing"
    save_options = {}
    image_format = {".jpg": "JPEG", ".jpeg": "JPEG", ".png": "PNG",
                    ".webp": "WEBP"}[policy["extension"]]
    if image_format in {"JPEG", "WEBP"}:
        save_options.update(quality=policy["quality"], optimize=True)
    try:
        provenance_records = slapper_provenance.export_operations(
            document.layers, image.size)
        photo_manager.save_with_metadata(
            image, temporary, document.source_path, copyright_text,
            strip_gps=policy["strip_gps"], format=image_format,
            provenance_records=provenance_records, **save_options)
        os.replace(temporary, target)
    finally:
        if os.path.exists(temporary):
            try:
                os.remove(temporary)
            except OSError:
                pass
    manifest = {
        "schema": CONTRACT_VERSION,
        "status": "prepared",
        "prepared_at": datetime.now(timezone.utc).isoformat(),
        "site_name": profile.get("name", ""),
        "site_url": profile.get("site_url", ""),
        "source_name": os.path.basename(document.source_path),
        "source_sha256": photo_manager.content_hash(document.source_path),
        "derivative_name": os.path.basename(target),
        "derivative_sha256": photo_manager.content_hash(target),
        "source_dimensions": list(source_size),
        "dimensions": list(image.size),
        "format": image_format,
        "quality": policy["quality"],
        "policy_source": policy_source,
        "colour_space": policy["colour_space"],
        "gps_removed": policy["strip_gps"],
    }
    manifest_path = target + ".snapstage.json"
    photo_manager.atomic_json(manifest_path, manifest)
    return target, manifest_path, manifest


# ===== SNAPSMACK EOF =====
