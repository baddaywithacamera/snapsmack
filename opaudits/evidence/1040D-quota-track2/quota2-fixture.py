"""Before/after admin captures for PM 16765 track 2. Borrowed from Codex's
C:/snapsmack/builds/1040d-admin-style-quota/quota-fixture.py: patches the repo's own
tools/browser-tests/admin-pixel-fixture.py (port, page script, seeded data) and runs it.
usage: python quota2-fixture.py <plain|populated> --apache .. --php .. --mariadb .. --output ..
(run from the checkout being measured)"""
import os, sys
from pathlib import Path
state = sys.argv.pop(1)
if state not in {"plain", "populated"}:
    raise ValueError(state)
os.environ["QUOTA_FIXTURE_STATE"] = state
entry = Path("tools/browser-tests/admin-pixel-fixture.py").resolve()
source = entry.read_text(encoding="utf-8")
settings = {"multisite_role": "hub"}
if state == "populated":
    settings.update({"slickr_cover_image_id": "1"})
extra = "".join(f", {k!r}: {v!r}" for k, v in settings.items())
init = f"""        totp = site / "core/totp.php"
        totp_src = totp.read_text(encoding="utf-8")
        if "function totp_generate_secret(): string {{" not in totp_src:
            raise RuntimeError("totp seam changed")
        # The fixture copy only: a fixed secret so the 2FA setup view (QR and key) renders the same twice.
        totp.write_text(totp_src.replace("function totp_generate_secret(): string {{", "function totp_generate_secret(): string {{ return 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP';", 1), encoding="utf-8")
        with conn.cursor() as cur:
            if {state!r} == "populated":
                cur.execute("UPDATE snap_settings SET setting_val='slickr' WHERE setting_key='active_skin'")
                # 2FA stays OFF: turning it on makes the fixture login ask for a
                # code. Styles only on the 2FA-on view are left inline.
                rows = [("https://spoke-one.example.test", "Fixture Spoke One", "fixture-key-1"), ("https://spoke-two.example.test", "Fixture Spoke Two", "fixture-key-2")]
                cur.executemany("INSERT INTO snap_multisite_nodes (role,status,site_url,site_name,api_key_local) VALUES ('spoke','active',%s,%s,%s)", rows)
"""
changes = {
    "18443": "18453",
    'str(Path(__file__).with_name("admin-pixel-gate.cjs"))': repr(str(Path(__file__).with_name("quota2-demo.cjs"))),
    '"login_slug": "fixture-admin-entry"': '"login_slug": "fixture-admin-entry"' + extra,
    '        cert, key = runtime': init + '        cert, key = runtime',
}
for old, new in changes.items():
    if old not in source:
        raise RuntimeError(f"Installation fixture seam changed: {old}")
    source = source.replace(old, new)
exec(compile(source, str(entry), "exec"), {"__name__": "__main__", "__file__": str(entry)})
