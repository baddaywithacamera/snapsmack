"""Resumable, idempotent, read-back-verified Ghost-to-SMACKTALK orchestration."""

# SNAPSMACK_EOF_HEADER
# Last non-empty line must be the Python SNAPSMACK EOF marker.

from __future__ import annotations

import html
import re
import tempfile
import threading
from datetime import datetime, timedelta

from . import archive_reader


class _Stopped(Exception):
    """The owner stopped the import part way through one item."""


class PictureUnavailable(RuntimeError):
    """One picture could not be read, so its post must wait."""


def _about_one_item(exc: Exception) -> bool:
    return isinstance(exc, PictureUnavailable) or bool(getattr(exc, "item_only", False))


def _replace_image(content: str, url: str, code: str, *, every: bool) -> tuple[str, int]:
    """Put the site's picture code where the export has this picture.

    Compares the decoded address: in HTML an "&" is written "&amp;".
    """
    done = 0

    def swap(match):
        nonlocal done
        if (done and not every) or html.unescape(match.group(2)).strip() != url.strip():
            return match.group(0)
        done += 1
        return code

    content = re.sub(r"<img\b[^>]*?\bsrc\s*=\s*(['\"])(.*?)\1[^>]*>", swap, content, flags=re.I | re.S)
    return content, done


def _same_moment(utc: str, there: str) -> bool:
    """The site answers in its own time zone, and does not say which. Zones are
    whole quarter hours from UTC, 14 hours at most."""
    try:
        apart = datetime.fromisoformat(there) - datetime.fromisoformat(utc)
    except ValueError:
        return False
    return abs(apart) <= timedelta(hours=14) and not apart % timedelta(minutes=15)


class ImportEngine:
    def __init__(self, blog, client, store, *, preserve_published=False,
                 fetch_media=True, on_log=None, on_progress=None):
        self.blog = blog
        self.client = client
        self.store = store
        self.preserve_published = preserve_published
        self.fetch_media = fetch_media
        self.on_log = on_log or (lambda _message: None)
        self.on_progress = on_progress or (lambda _done, _total, _message: None)
        self.cancelled = threading.Event()
        self._destinations: dict[str, tuple[str, int]] = {}
        self._uploaded_media: dict[str, int] = {}

    def cancel(self):
        self.cancelled.set()

    def _publication(self, entry) -> str:
        return entry.status if self.preserve_published else "draft"

    def _prior(self, entry, *, check_remote: bool = True) -> tuple[str, int] | None:
        if self.store is not None:
            local = self.store.state(entry.source_id)
            if local and local["state"] == "verified" and local["destination_id"]:
                return local["destination_type"], int(local["destination_id"])
        if not check_remote or self.client is None:
            return None
        remote = self.client.lookup(self.blog.source_id, entry.kind, entry.source_id)
        if remote.get("found"):
            mapped = remote["mapping"]
            return mapped["destination_type"], int(mapped["destination_id"])
        there = self.client.find_by_slug(entry.kind, entry.slug)
        if there is not None:
            if self._same_post(entry, there):
                return entry.kind, int(there["id"])
            self.on_log(f"The site already has a different {entry.kind} at '{entry.slug}'. "
                        "This one gets an address of its own.")
        return None

    def _sent_time(self, entry) -> str:
        """Marked as UTC, the site turns it into its own time zone."""
        when = entry.published or entry.created
        return f"{when}Z" if when and not self.blog.site_times else when

    @staticmethod
    def _same_post(entry, there) -> bool:
        """A new export of the same blog has a new export id, so the address is
        the only trace of an earlier import. The address alone is not enough:
        many blogs have an "about". The date came from the export, so it must agree."""
        when = entry.published or entry.created
        if when:
            return _same_moment(when, str(there.get("created_at") or "")[:19])
        return str(there.get("title") or "") == (entry.title or "Untitled")

    def dry_run(self, selected_ids=None, *, check_remote: bool = False) -> dict:
        chosen = [e for e in self.blog.entries if selected_ids is None or e.source_id in selected_ids]
        posts = sum(1 for e in chosen if e.kind == "post")
        pages = sum(1 for e in chosen if e.kind == "page")
        unique_images = {m.url for e in chosen for m in e.media if m.url}
        unique_tags = {t for e in chosen for t in e.tags if t}
        leftover_details = [
            f"{e.kind.upper()} '{e.slug}': {lc.kind} — {lc.detail}"
            for e in chosen for lc in e.leftover_cards
        ]
        already_imported = 0
        for e in chosen:
            if self._prior(e, check_remote=check_remote) is not None:
                already_imported += 1
        return {
            "posts": posts,
            "pages": pages,
            "images": len(unique_images),
            "tags": len(unique_tags),
            "total": len(chosen),
            "already_imported": already_imported,
            "to_import": len(chosen) - already_imported,
            "leftover_cards": len(leftover_details),
            "leftover_details": leftover_details,
        }

    def _media_content(self, entry, tempdir) -> tuple[str, list[int], int | None]:
        content = entry.content_html
        ids: list[int] = []
        featured_id: int | None = None
        if not self.fetch_media:
            return content, ids, featured_id

        for index, ref in enumerate(entry.media):
            if self.cancelled.is_set():
                raise _Stopped()
            if ref.url in self._uploaded_media:
                image_id = self._uploaded_media[ref.url]
            else:
                media_source = f"{entry.source_id}:media:{index}"
                remote = self.client.lookup(self.blog.source_id, "media", media_source)
                if remote.get("found"):
                    image_id = int(remote["mapping"]["destination_id"])
                else:
                    try:
                        path, checksum, _mime = archive_reader.resolve_media(
                            ref.url,
                            media_root=self.blog.media_root,
                            zip_path=self.blog.zip_path,
                            tempdir=tempdir,
                        )
                    except Exception as exc:
                        raise PictureUnavailable(f"picture {ref.url}: {exc}") from exc
                    result = self.client.upload_media(
                        path, self.blog.source_id, media_source,
                        alt=ref.alt, source_checksum=checksum,
                    )
                    image_id = int(result.get("image_id") or result.get("asset_id"))
                    self.client.verify("media", image_id)
                self._uploaded_media[ref.url] = image_id

            if image_id not in ids:
                ids.append(image_id)
            if ref.context == "feature" and featured_id is None:
                featured_id = image_id

            code = f"[img:g{image_id}]"
            content, count = _replace_image(content, ref.url, code, every=True)
            # A figure holding only the picture goes; one with a caption stays.
            content = re.sub(r"<figure\b[^>]*>\s*" + re.escape(code) + r"\s*</figure>",
                             code, content, flags=re.I)
            if not count and ref.context != "feature":
                content += f"\n[img:g{image_id}]"

        if featured_id is None and ids:
            featured_id = ids[0]
        return content, ids, featured_id

    def run(self, selected_ids=None) -> dict:
        chosen = [e for e in self.blog.entries if selected_ids is None or e.source_id in selected_ids]
        dry = self.dry_run(selected_ids, check_remote=False)
        self.on_log(
            f"Dry run: {dry['posts']} posts, {dry['pages']} pages, "
            f"{dry['images']} images, {dry['tags']} tags, "
            f"{dry['leftover_cards']} leftover Ghost cards."
        )
        for detail in dry["leftover_details"]:
            self.on_log(f"WARN: {detail}")

        self.store.seed(chosen)
        preflight = self.client.preflight()
        if not preflight.get("compatible"):
            raise RuntimeError("GHOSTED imports into SMACKTALK sites only.")
        if not preflight.get("import_authorized"):
            raise RuntimeError("Open a one-hour import authorization on the destination site.")

        total = len(chosen)
        done = 0
        created = 0
        already_imported = 0
        not_imported: list[str] = []

        with tempfile.TemporaryDirectory(prefix="ghosted-") as tempdir:
            for entry in chosen:
                if self.cancelled.is_set():
                    break
                prior = self._prior(entry, check_remote=True)
                if prior:
                    dtype, dest_id = prior
                    self._destinations[entry.source_id] = (dtype, dest_id)
                    self.store.mark(
                        entry.source_id, "verified",
                        destination_type=dtype, destination_id=dest_id,
                        message="Already imported",
                    )
                    already_imported += 1
                    self.on_log(f"SKIP (idempotent): {entry.kind} '{entry.slug}' -> {dtype} #{dest_id}")
                else:
                    self.store.mark(entry.source_id, "running")
                    try:
                        content, image_ids, featured_id = self._media_content(entry, tempdir)
                    except _Stopped:
                        # Sent without the rest of its pictures it would count as
                        # finished, and they would never follow.
                        self.store.mark(entry.source_id, "pending", message="Stopped")
                        break
                    except Exception as exc:
                        if not _about_one_item(exc):
                            raise
                        self._leave_out(entry, exc, not_imported)
                        done += 1
                        self.on_progress(done, total, entry.title or entry.slug)
                        continue
                    body = {
                        "source_site_id": self.blog.source_id,
                        "source_type": entry.kind,
                        "source_id": entry.source_id,
                        "source_checksum": entry.source_sha256,
                        "title": entry.title or "Untitled",
                        "content": content,
                        "excerpt": entry.excerpt,
                        "created_at": self._sent_time(entry),
                        "slug": entry.slug,
                        "status": self._publication(entry),
                        "tags": " ".join(t.replace(" ", "-") for t in entry.tags if t),
                        "bucket_image_ids": image_ids,
                        "featured_image_id": featured_id,
                    }
                    try:
                        result = (
                            self.client.create_post(body)
                            if entry.kind == "post"
                            else self.client.create_page(body)
                        )
                    except Exception as exc:
                        if not _about_one_item(exc):
                            raise
                        self._leave_out(entry, exc, not_imported)
                        done += 1
                        self.on_progress(done, total, entry.title or entry.slug)
                        continue
                    dtype = entry.kind
                    dest_id = int(result[f"{dtype}_id"])
                    self.client.verify(dtype, dest_id)
                    self._destinations[entry.source_id] = (dtype, dest_id)
                    self.store.mark(
                        entry.source_id, "verified",
                        destination_type=dtype, destination_id=dest_id,
                    )
                    created += 1
                done += 1
                self.on_progress(done, total, entry.title or entry.slug)

        summary = dict(self.store.summary())
        summary["created"] = created
        summary["already_imported"] = already_imported
        summary["leftover_cards"] = dry["leftover_cards"]
        return {"summary": summary, "dry_run": dry, "destinations": dict(self._destinations),
                "not_imported": not_imported, "cancelled": self.cancelled.is_set()}

    def _leave_out(self, entry, exc, not_imported):
        """One item that cannot come across must not hold back the rest."""
        line = f"NOT IMPORTED: {entry.kind} '{entry.title or entry.slug}': {exc}"
        self.store.mark(entry.source_id, "failed", message=str(exc))
        not_imported.append(line)
        self.on_log(line)

# ===== SNAPSMACK EOF =====
