"""In-memory key ledger used only by the Qt tests."""

from datetime import datetime, timedelta, timezone

from keysplease_core.models import SiteKeyRecord, compute_attention_flags
from keysplease_core.providers import SiteRead


class FakeKeysProvider:
    def __init__(self):
        now = datetime.now(timezone.utc)
        soon = (now + timedelta(days=10)).isoformat()
        self._records = [
            SiteKeyRecord("https://first.invalid", "First", 101, "Posting key", "sybu", "aa11bb22",
                          "2026-06-01", soon, "2026-11-16", True),
            SiteKeyRecord("https://first.invalid", "First", 102, "Backup key", "suyb", "cc33dd44",
                          "2026-04-01", None, None, True),
            SiteKeyRecord("https://second.invalid", "Second", 201, "Old import key", "smackpress", "ee55ff66",
                          "2025-11-01", None, "2026-10-01", False),
        ]
        self.site_reads = []

    def list_keys(self):
        self.site_reads = [
            SiteRead("https://first.invalid", "First", sum(row.site_name == "First" for row in self._records)),
            SiteRead("https://second.invalid", "Second", sum(row.site_name == "Second" for row in self._records)),
            SiteRead("https://third.invalid", "Third", error="HTTP 403: Only a hub may inspect fleet keys"),
        ]
        for row in self._records:
            row.flags = compute_attention_flags(row, row.key_prefix)
        return list(self._records)

    def revoke_key(self, record, password, totp):
        record.is_active = False
        return "Site reported revoked; verified by fresh read."

    def delete_key(self, record, password, totp):
        if record.is_active:
            raise PermissionError("Live key must be revoked before it can be deleted (SS-1400).")
        self._records.remove(record)
        return "Site reported deleted; verified by fresh read."


# ===== SNAPSMACK EOF =====
