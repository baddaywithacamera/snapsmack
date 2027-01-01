"""Read and change API key metadata through the discovered site's own API."""

from dataclasses import dataclass
from ipaddress import ip_address
from urllib.parse import urlsplit

import requests
import snap_profiles
import snap_site_scope

from .models import SiteKeyRecord, compute_attention_flags


@dataclass(frozen=True)
class SiteRead:
    site_url: str
    site_name: str
    count: int = 0
    error: str = ""


class FleetKeysProvider:
    def __init__(self, *, profiles=snap_profiles.list_profiles, session=None):
        self._profiles = profiles
        self._session = session if session is not None else requests.Session()
        self._sites = {}
        self.site_reads: list[SiteRead] = []

    def _request(self, site, route, *, body=None):
        url = site["site_url"]
        parts = urlsplit(url)
        host = parts.hostname
        if not host or parts.username is not None or parts.query or parts.fragment:
            raise ValueError("The discovered site URL is invalid.")
        try:
            loopback = ip_address(host).is_loopback
        except ValueError:
            loopback = host == "localhost"
        if parts.scheme != "https" and not (parts.scheme == "http" and loopback):
            raise ValueError("This site needs HTTPS for key management.")

        key = str((site.get("extras") or {}).get("api_key_local") or "").strip()
        if not key:
            raise PermissionError("Full site key unavailable. Refresh discovery in SNAP HQ.")
        try:
            reply = self._session.request(
                "GET" if body is None else "POST",
                url + "/api.php",
                params={"route": "multisite/" + route},
                headers={
                    "Authorization": "Bearer " + key,
                    "Accept": "application/json",
                    "Cache-Control": "no-cache",
                    **snap_site_scope.header(url),
                },
                json=body,
                timeout=15,
                allow_redirects=False,
            )
        except requests.RequestException as exc:
            raise RuntimeError("Could not reach this site's API.") from exc
        if 300 <= reply.status_code < 400:
            raise RuntimeError("The site redirected the API request.")
        try:
            payload = reply.json()
        except ValueError as exc:
            raise RuntimeError(f"The site returned HTTP {reply.status_code} without JSON.") from exc
        if not isinstance(payload, dict):
            raise RuntimeError("The site returned an invalid API response.")
        if not 200 <= reply.status_code < 300 or payload.get("ok") is not True:
            reason = str(payload.get("error") or payload.get("message") or "The site refused the request.")
            for secret in [key, (body or {}).get("reauth_password"), (body or {}).get("reauth_totp")]:
                if secret:
                    reason = reason.replace(secret, "[redacted]")
            raise RuntimeError(f"HTTP {reply.status_code}: {' '.join(reason.split())}")
        return payload

    def _read_site(self, site):
        data = self._request(site, "keys").get("keys")
        if not isinstance(data, list):
            raise RuntimeError("The site did not return a key list.")
        records = []
        ids = set()
        for row in data:
            try:
                key_id = int(row["id"])
                enabled = row["is_active"]
                if key_id <= 0 or key_id in ids or enabled not in (0, 1, "0", "1"):
                    raise ValueError()
                record = SiteKeyRecord(
                    site["site_url"], site["name"], key_id,
                    str(row["label"]), str(row["key_type"]), str(row["key_prefix"])[:8],
                    str(row.get("created_at") or ""), row.get("expires_at"),
                    row.get("last_used_at"), bool(int(enabled)),
                )
            except (KeyError, TypeError, ValueError) as exc:
                raise RuntimeError("The site returned incomplete or invalid key metadata.") from exc
            ids.add(key_id)
            field = "api_key_" + record.key_type
            extras = site.get("extras") or {}
            desktop_key = extras.get(field)
            if record.key_type == "sybu":
                desktop_key = desktop_key or site.get("api_key")
            prefix = str(desktop_key)[:8] if desktop_key else None
            if not record.is_active and prefix != record.key_prefix:
                prefix = None
            record.flags = compute_attention_flags(record, prefix)
            if prefix is None:
                # An API key can be used by an external client or another
                # desktop. An unreported local copy is not proof of a fault.
                record.flags = [flag for flag in record.flags if flag != "DESKTOP COPY MISSING"]
            records.append(record)
        return records

    def list_keys(self):
        self._sites = {}
        self.site_reads = []
        records = []
        for profile in self._profiles():
            url = str(profile.get("site_url") or "").strip().rstrip("/")
            if not url or url in self._sites:
                continue
            site = {**profile, "site_url": url, "name": str(profile.get("name") or url)}
            self._sites[url] = site
            try:
                keys = self._read_site(site)
            except (RuntimeError, PermissionError, ValueError) as exc:
                self.site_reads.append(SiteRead(url, site["name"], error=str(exc)))
            else:
                self.site_reads.append(SiteRead(url, site["name"], count=len(keys)))
                records.extend(keys)
        return records

    def _site(self, site_url):
        site = self._sites.get(site_url.strip().rstrip("/"))
        if site is None:
            raise ValueError("Select a site discovered in SNAP HQ.")
        return site

    def _change(self, verb, record, password, totp):
        site = self._site(record.site_url)
        acknowledged = self._request(site, f"keys/{verb}", body={
            "key_id": record.key_id,
            "reauth_password": password,
            "reauth_totp": totp,
        })
        expected_action = "revoked" if verb == "revoke" else "deleted"
        if acknowledged.get("key_id") != record.key_id or acknowledged.get("action") != expected_action:
            raise RuntimeError("The site returned an unexpected action receipt. Refresh before retrying.")
        try:
            fresh = self._read_site(site)
        except (RuntimeError, PermissionError, ValueError) as exc:
            raise RuntimeError(f"The site reported {expected_action}, but verification failed: {exc}") from exc
        current = next((row for row in fresh if row.key_id == record.key_id), None)
        verified = current is None if verb == "delete" else (
            current is not None and not current.is_active and current.key_prefix == record.key_prefix
        )
        if not verified:
            raise RuntimeError(f"The site reported {expected_action}, but its current key list did not confirm it.")
        return f"Site reported {expected_action}; verified by fresh read."

    def revoke_key(self, record, password, totp):
        return self._change("revoke", record, password, totp)

    def delete_key(self, record, password, totp):
        return self._change("delete", record, password, totp)

    def rotate_login(self, hub_url, slug, password, totp):
        return self._request(self._site(hub_url), "login-address/rotate", body={
            "slug": slug,
            "interval_months": 1,
            "reauth_password": password,
            "reauth_totp": totp,
        })


# ===== SNAPSMACK EOF =====
