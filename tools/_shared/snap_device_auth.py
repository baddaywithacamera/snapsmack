"""Device-bound authorization shared by SNAP HQ, SNAP SLAPPER and LEWK AGAIN.

SNAP HQ owns activation and renewal.  Its Ed25519 private key lives in Windows
Credential Manager; companion apps only read and verify the CMS-signed cached
entitlement.  The online CMS remains authoritative.

# SNAPSMACK_EOF_HEADER
#     # ===== SNAPSMACK EOF =====
"""

from __future__ import annotations

import base64
import hashlib
import json
import locale
import os
import platform
import secrets
import socket
import tempfile
import threading
import time
from contextlib import contextmanager
from datetime import datetime
from urllib.parse import urlparse

import requests
from cryptography.hazmat.primitives.asymmetric.ed25519 import Ed25519PrivateKey, Ed25519PublicKey
from cryptography.hazmat.primitives.serialization import Encoding, NoEncryption, PrivateFormat, PublicFormat

import snap_home
import snap_native_creds

if os.name == "nt":
    import msvcrt
else:
    import fcntl

_CRED_SITE = "https://desktop-auth.snapsmack.local"
_CRED_PRIVATE = "device-private-key"
_STATE_FILE = "desktop_entitlement.json"


def _b64u(raw: bytes) -> str:
    return base64.urlsafe_b64encode(raw).decode("ascii").rstrip("=")


def _unb64u(text: str) -> bytes:
    return base64.urlsafe_b64decode(text + "=" * ((4 - len(text) % 4) % 4))


def _state_path() -> str:
    return os.path.join(snap_home.auth_dir(), _STATE_FILE)


_LOCK = threading.RLock()
_lock_depth = 0


@contextmanager
def _state_lock():
    """Hold the authorization file for one read, check and write.

    SNAP HQ and every desktop tool use the same file, so a lock inside one
    program is not enough. Never held while waiting for a site.
    """
    global _lock_depth
    with _LOCK:
        if _lock_depth:
            yield
            return
        with open(_state_path() + ".lock", "a+b") as handle:
            deadline = time.monotonic() + 10
            while True:
                try:
                    handle.seek(0)
                    if os.name == "nt":
                        msvcrt.locking(handle.fileno(), msvcrt.LK_NBLCK, 1)
                    else:
                        fcntl.flock(handle.fileno(), fcntl.LOCK_EX | fcntl.LOCK_NB)
                    break
                except OSError:
                    if time.monotonic() >= deadline:
                        raise RuntimeError(
                            "Another SnapSmack program is using the authorization file. "
                            "Try again.") from None
                    time.sleep(.02)
            _lock_depth = 1
            try:
                yield
            finally:
                _lock_depth = 0
                handle.seek(0)
                if os.name == "nt":
                    msvcrt.locking(handle.fileno(), msvcrt.LK_UNLCK, 1)
                else:
                    fcntl.flock(handle.fileno(), fcntl.LOCK_UN)


def _same_authorization(left: dict, right: dict) -> bool:
    return (left.get("site_url"), left.get("entitlement")) == (
        right.get("site_url"), right.get("entitlement"))


def _read_state() -> dict:
    try:
        with open(_state_path(), "r", encoding="utf-8") as handle:
            value = json.load(handle)
        return value if isinstance(value, dict) else {}
    except (OSError, ValueError):
        return {}


def _write_state(value: dict) -> None:
    directory = snap_home.auth_dir()
    fd, temporary = tempfile.mkstemp(prefix="desktop-auth-", suffix=".tmp", dir=directory)
    try:
        with os.fdopen(fd, "w", encoding="utf-8") as handle:
            json.dump(value, handle, separators=(",", ":"), sort_keys=True)
            handle.flush()
            os.fsync(handle.fileno())
        os.replace(temporary, _state_path())
    finally:
        if os.path.exists(temporary):
            os.unlink(temporary)


def _saved_private_key() -> Ed25519PrivateKey | None:
    encoded = snap_native_creds.get_site(_CRED_SITE, _CRED_PRIVATE)
    return Ed25519PrivateKey.from_private_bytes(base64.b64decode(encoded)) if encoded else None


def _private_key() -> Ed25519PrivateKey:
    saved = _saved_private_key()
    if saved:
        return saved
    key = Ed25519PrivateKey.generate()
    raw = key.private_bytes(Encoding.Raw, PrivateFormat.Raw, NoEncryption())
    if not snap_native_creds.set_site(_CRED_SITE, _CRED_PRIVATE, base64.b64encode(raw).decode("ascii")):
        raise RuntimeError("SNAP HQ could not protect its device key in Windows Credential Manager.")
    return key


def device_metadata(hq_version: str = "") -> dict:
    language = locale.getlocale()[0] or ""
    timezone = datetime.now().astimezone().tzname() or ""
    return {
        "device_name": socket.gethostname(), "locale": language, "timezone": timezone,
        "os": f"{platform.system()} {platform.release()} {platform.machine()}", "hq_version": hq_version,
    }


def _endpoint(site_url: str, action: str) -> str:
    return site_url.rstrip("/") + "/api.php?route=desktop-auth/" + action


def _verify_and_store(site_url: str, entitlement: dict, *, allow_new_server_key: bool,
                      asked_about: dict | None = None) -> dict:
    with _state_lock():
        current = _read_state()
        if asked_about is not None and not _same_authorization(current, asked_about):
            return decision(current)
        return _check_and_write(site_url, entitlement,
                                allow_new_server_key=allow_new_server_key)


def _check_and_write(site_url: str, entitlement: dict, *, allow_new_server_key: bool) -> dict:
    payload_text = str(entitlement.get("payload", ""))
    signature = _unb64u(str(entitlement.get("signature", "")))
    public64 = str(entitlement.get("server_public_key", ""))
    state = _read_state()
    pinned = str(state.get("server_public_key", ""))
    if pinned and public64 != pinned:
        raise RuntimeError("The CMS authorization signing key changed. Refusing an untrusted entitlement.")
    if not pinned and not allow_new_server_key:
        raise RuntimeError("No CMS signing key is pinned. Activate this SNAP HQ first.")
    public_raw = base64.b64decode(public64, validate=True)
    Ed25519PublicKey.from_public_bytes(public_raw).verify(signature, payload_text.encode("ascii"))
    payload = json.loads(_unb64u(payload_text).decode("utf-8"))
    private = _private_key()
    own_public = private.public_key().public_bytes(Encoding.Raw, PublicFormat.Raw)
    if payload.get("fingerprint") != hashlib.sha256(own_public).hexdigest():
        raise RuntimeError("The entitlement belongs to a different computer.")
    now = int(time.time())
    previous_seen = int(state.get("last_clock", 0) or 0)
    if previous_seen and now + 300 < previous_seen:
        raise RuntimeError("The system clock moved backwards. Go online in SNAP HQ to verify authorization.")
    stored = {"site_url": site_url.rstrip("/"), "server_public_key": public64,
              "entitlement": entitlement, "payload": payload, "last_clock": now,
              "verified_at": now}
    _write_state(stored)
    return decision(stored)


def activate(site_url: str, activation_code: str, hq_version: str = "") -> dict:
    key = _private_key()
    public = key.public_key().public_bytes(Encoding.Raw, PublicFormat.Raw)
    body = {"activation_code": activation_code.strip(), "public_key": base64.b64encode(public).decode("ascii"),
            **device_metadata(hq_version)}
    response = requests.post(_endpoint(site_url, "activate"), json=body, timeout=30)
    data = response.json()
    if not response.ok or not data.get("ok"):
        raise RuntimeError(str(data.get("error") or f"Activation failed ({response.status_code})."))
    return _verify_and_store(site_url, data["entitlement"], allow_new_server_key=True)


def enroll(site_url: str, hub_key: str, username: str, password: str,
           totp_code: str, hq_version: str = "") -> dict:
    """Bind this device in one step after password + TOTP verification."""
    key = _private_key()
    public = key.public_key().public_bytes(Encoding.Raw, PublicFormat.Raw)
    body = {
        "username": username.strip(), "password": password,
        "totp_code": totp_code.strip(),
        "public_key": base64.b64encode(public).decode("ascii"),
        **device_metadata(hq_version),
    }
    response = requests.post(
        _endpoint(site_url, "enroll"), json=body,
        headers={"Authorization": f"Bearer {hub_key.strip()}"}, timeout=30)
    try:
        data = response.json()
    except ValueError as exc:
        raise RuntimeError(f"The CMS returned an unexpected response ({response.status_code}).") from exc
    if not response.ok or not data.get("ok"):
        detail = str(data.get("error") or data.get("message") or "").strip()
        if response.status_code == 404 and detail == "Unknown API endpoint":
            raise RuntimeError("This CMS has not yet been updated for seamless device authorization.")
        raise RuntimeError(detail or f"Authorization failed ({response.status_code}).")
    return _verify_and_store(site_url, data["entitlement"], allow_new_server_key=True)


def refresh(hq_version: str = "") -> dict:
    state = _read_state()
    site_url = str(state.get("site_url", ""))
    device_id = str((state.get("payload") or {}).get("device_id", ""))
    if not site_url or not device_id:
        raise RuntimeError("This SNAP HQ has not been authorized.")
    # With no readable key, still ask. The site answers "blocked" or "disabled"
    # before it looks at the signature, so that refusal is honoured; any other
    # answer leaves the cached copy alone. The stand-in key is never saved: a key
    # that could not be read this once must not be replaced by one the site does
    # not know.
    saved_key = _saved_private_key()
    key = saved_key or Ed25519PrivateKey.generate(); body = device_metadata(hq_version)
    raw = json.dumps(body, separators=(",", ":"), sort_keys=True).encode("utf-8")
    url = _endpoint(site_url, "status"); path = urlparse(url).path
    stamp = str(int(time.time())); nonce = secrets.token_urlsafe(24)
    proof = b"\n".join([b"POST", path.encode(), stamp.encode(), nonce.encode(), hashlib.sha256(raw).hexdigest().encode()])
    headers = {"Content-Type":"application/json", "X-Snap-Device":device_id, "X-Snap-Timestamp":stamp,
               "X-Snap-Nonce":nonce, "X-Snap-Signature":_b64u(key.sign(proof))}
    response = requests.post(url, data=raw, headers=headers, timeout=30); data=response.json()
    # This answer is about the authorization held when the question was sent. If
    # the computer was authorized again while it was on its way, it is out of date.
    # Both branches check that and write under one lock.
    if not response.ok or not data.get("ok"):
        with _state_lock():
            current = _read_state()
            if not _same_authorization(current, state):
                return decision(current)
            if response.status_code == 403:
                for gone in ("entitlement", "payload"):
                    current.pop(gone, None)
                current["revoked_at"] = int(time.time())
                current["revoked_reason"] = str(data.get("error") or "This device was revoked.")
                _write_state(current)
        # REVOCATION HAS TO LAND SOMEWHERE. SS-1418, Muse's third finding: a
        # cached signed entitlement ignored a later revocation until its own
        # expiry, so disabling a device in the CMS did nothing for up to three
        # months. An offline token cannot learn it was revoked -- but the
        # moment this machine IS online and the site says the device is
        # disabled or blocked, the cached copy has been answered and must go.
        #
        # Only on an explicit 403 from the site. A timeout, a DNS failure or a
        # 500 leaves the cache alone: losing authorization because the wifi
        # dropped is the lockout this whole ticket is trying to avoid.
        if saved_key is None and response.status_code == 401:
            raise RuntimeError("SNAP HQ could not read this computer's device key.")
        raise RuntimeError(str(data.get("error") or f"Authorization check failed ({response.status_code})."))
    return _verify_and_store(site_url, data["entitlement"], allow_new_server_key=False,
                             asked_about=state)


CLOCK_SKEW_TOLERANCE = 300        # the same slack _verify_and_store allows

# How far ahead of the last known time a reading may be and still be believed
# as a new high-water mark. A dead BIOS battery or a bad timezone write can
# throw a clock years forward; recording that as "the latest time we have
# seen" would restrict the machine for good, offline, which is the lockout
# this ticket exists to prevent. Anything beyond this is used for the expiry
# comparison but not remembered.
CLOCK_HIGH_WATER_SANITY = 400 * 86400

# Only rewrite the state file when the mark actually moves by this much, so a
# function that gates features is not writing to disk on every call.
CLOCK_HIGH_WATER_STEP = 3600


def _signed_baseline(payload: dict) -> int:
    """A time this machine did not choose: the server signed it.

    SS-1418 r3, Codex's second FAIL. The sanity bound on the high-water mark
    needs something to be sane RELATIVE TO, and on a state file written
    before r2 there is no last_clock and no high-water mark to use. The
    entitlement itself carries server-stamped times, and the signature over
    it has already been verified by the time this is reached, so they are the
    one clock reading on the machine that the machine cannot have invented.
    """
    best = 0
    for field in ("issued_at", "term_started_at"):
        try:
            best = max(best, int(payload.get(field, 0) or 0))
        except (TypeError, ValueError):
            continue
    return best


def _advance_clock_high_water(state: dict, now: int, latest_seen: int,
                              *, persist: bool, signed_baseline: int = 0) -> None:
    """Remember the latest plausible time this machine has reported.

    Refuses to remember a reading that is absurdly far ahead, because a clock
    that jumps to 2099 and is then corrected would otherwise leave the owner
    restricted forever with no way back except going online.

    SS-1418 r3. That refusal used to read:

        if latest_seen and now > latest_seen + CLOCK_HIGH_WATER_SANITY:

    and the `latest_seen and` is the whole bug. On a state file written
    before r2 there is no last_clock and no high-water mark, so latest_seen
    is 0, the guard short-circuits away, and the absurd reading IS written
    down. Correcting the clock afterwards then looks like a rollback and the
    owner is restricted offline with no way back -- the exact outcome the
    guard exists to prevent, on the exact states the branch went out of its
    way to keep working. Codex reproduced it end to end.

    This is the second time in this ticket a truthiness short-circuit has
    skipped a check I had written correctly (the first was $renewable in the
    PHP). Both times the test supplied the value that kept the guard alive --
    here, last_clock=NOW in the wild-jump test.

    So the bound always has a baseline now. When the machine has recorded
    nothing, the entitlement's own signed timestamps stand in; they are not
    this machine's opinion of the time.
    """
    if not persist or now <= latest_seen + CLOCK_HIGH_WATER_STEP:
        return
    baseline = max(latest_seen, signed_baseline)
    if now > baseline + CLOCK_HIGH_WATER_SANITY:
        # No baseline at all would mean nothing is implausible, so a state
        # carrying neither a recorded clock nor a usable signed time records
        # nothing rather than recording anything.
        return
    try:
        with _state_lock():
            on_disk = _read_state()
            if not on_disk:
                return
            if now > int(on_disk.get("clock_high_water", 0) or 0):
                on_disk["clock_high_water"] = now
                _write_state(on_disk)
                state["clock_high_water"] = now
    except (OSError, ValueError, RuntimeError):
        # A machine that cannot write its own state must still be able to
        # use the software it has paid for.
        pass


def decision(state: dict | None = None, *, persist: bool | None = None) -> dict:
    """Verify the cached signature and return full/grace/restricted state.

    SS-1418. Two things were missing here, and both of them mattered because
    this is the function that actually gates features -- require_full() calls
    it, and it reads the CACHED entitlement without going near the server.

    1. IT DID NOT CHECK last_clock. _verify_and_store() refuses an entitlement
       when the clock has moved backwards, but that only runs when the machine
       is online. decision() ran on the cached copy and compared expiry
       against whatever time.time() said, so winding the system clock back
       turned an expired entitlement into a current one. The rollback check
       belongs on the side that makes the decision, not only on the side that
       stores it.

    The revocation half of the finding is NOT fixed here, because it cannot
    be: a signed offline token is valid until it expires, and no amount of
    local arithmetic can learn that the site revoked it. It is fixed in
    refresh(), which now drops the cached entitlement the moment the server
    says the device is disabled or blocked. See the note there.

    I tried to shorten grace here instead -- restrict a token whose last
    contact predated its own expiry -- and threw it away: the renew window is
    30 days, so a device that reaches expiry at all has normally been out of
    contact longer than the 14-day grace, and the check cut grace to nothing
    for the ordinary case. It would have locked an owner out on the first day
    of the window that exists to stop exactly that.

    Neither check below can lock an owner out of HQ. Both produce
    'restricted', which opens HQ with a renew prompt; the way out is to go
    online, and going online re-verifies and clears them.
    """
    # persist defaults to "only when we loaded the state ourselves": a caller
    # that hands in a dict is inspecting, not running the machine, and must
    # not have its scratch values written to the real file.
    if persist is None:
        persist = state is None
    state = state or _read_state(); entitlement = state.get("entitlement") or {}
    try:
        payload_text = str(entitlement["payload"]); public64 = str(state["server_public_key"])
        Ed25519PublicKey.from_public_bytes(base64.b64decode(public64, validate=True)).verify(
            _unb64u(str(entitlement["signature"])), payload_text.encode("ascii"))
        payload = json.loads(_unb64u(payload_text).decode("utf-8")); now=int(time.time())

        # THE LATEST TIME THIS MACHINE HAS EVER REPORTED, not merely the last
        # time it was online. SS-1418 r2, Codex's FAIL: comparing against
        # last_clock alone leaves the whole offline stretch open. His repro --
        # last online check 60 days before expiry, really 30 days after it,
        # clock wound back to the day before expiry -- lands later than
        # last_clock, so the rollback went unnoticed and an expired
        # entitlement read as full. My test had set last_clock to the real
        # current date, which is not what a long-offline device looks like,
        # and that is why it passed.
        #
        # Every decision now contributes its reading, so the window an
        # attacker can roll back into shrinks to "since HQ last ran" instead
        # of "since HQ was last online".
        #
        # WHAT THIS STILL CANNOT DO, said plainly rather than implied: a
        # machine that has never run HQ since the last online check can be
        # set to any time after that check. Nothing local can close that --
        # the entitlement is signed, not timestamped by a witness. It is
        # narrowed here, not eliminated.
        last_clock = int(state.get("last_clock", 0) or 0)
        high_water = int(state.get("clock_high_water", 0) or 0)
        latest_seen = max(last_clock, high_water)
        if latest_seen and now + CLOCK_SKEW_TOLERANCE < latest_seen:
            return {"status":"restricted","authorized":False,"payload":payload,
                    "site_url":state.get("site_url",""),
                    "reason":"clock_rollback",
                    "error":"The system clock moved backwards since the last check. "
                            "Go online in SNAP HQ to verify authorization."}
        _advance_clock_high_water(state, now, latest_seen, persist=persist,
                                  signed_baseline=_signed_baseline(payload))

        if now <= int(payload["expires_at"]):
            status = "full"
        elif now <= int(payload["grace_ends_at"]):
            status = "grace"
        else:
            status = "restricted"
        return {"status":status,"authorized":status in ("full","grace"),"payload":payload,
                "site_url":state.get("site_url","")}
    except Exception as exc:
        return {"status":"restricted","authorized":False,"error":str(exc)}


def require_full(feature: str = "This feature") -> None:
    result = decision()
    if not result["authorized"]:
        raise PermissionError(f"{feature} requires a current CMS authorization in SNAP HQ.")

# ===== SNAPSMACK EOF =====
