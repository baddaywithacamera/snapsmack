"""Fleet private login address generator, KeePassXC writer, and hub rotation client (SS-1875)."""

from __future__ import annotations

import json
import secrets
import shutil
import string
import subprocess
import urllib.error
import urllib.request

_ALPHABET = string.ascii_lowercase + string.digits


def generate_fleet_login_slug(length: int = 24) -> str:
    """Generate a random lowercase+digit slug (>=24 chars, ~124 bits at length 24)."""
    if length < 12 or length > 64:
        raise ValueError("Slug length must be between 12 and 64.")
    return "".join(secrets.choice(_ALPHABET) for _ in range(length))


def keepassxc_cli_available() -> str | None:
    """Return path to keepassxc-cli if installed on PATH, else None."""
    return shutil.which("keepassxc-cli")


def save_to_keepassxc(
    kdbx_path: str,
    entry_title: str,
    hub_url: str,
    login_slug: str,
    cli_path: str | None = None,
) -> tuple[bool, str]:
    """Write-only save into KeePassXC via keepassxc-cli add (KeePassXC prompts for its own DB password)."""
    exe = cli_path or keepassxc_cli_available()
    if not exe:
        return False, "keepassxc-cli not found; copy the address into KeePassXC manually."
    full_url = f"{hub_url.rstrip('/')}/{login_slug.lstrip('/')}"
    cmd = [
        exe,
        "add",
        "--url",
        full_url,
        "--username",
        "fleet-login-address",
        kdbx_path,
        entry_title,
    ]
    res = subprocess.run(cmd, input=f"{login_slug}\n{login_slug}\n", text=True)
    if res.returncode != 0:
        return False, f"keepassxc-cli exited with code {res.returncode}."
    return True, "Saved to KeePassXC."


def rotate_fleet_login(
    hub_url: str,
    hub_api_key: str,
    slug: str,
    interval_months: int,
    password: str,
    totp: str,
    timeout: int = 15,
) -> dict:
    """Push a new fleet login address to the hub via POST multisite/login-address/rotate."""
    if not password.strip() or not totp.strip().isdigit() or len(totp.strip()) != 6:
        raise PermissionError("Password and 6-digit TOTP required for step-up.")
    endpoint = f"{hub_url.rstrip('/')}/api.php?route=multisite/login-address/rotate"
    payload = json.dumps({
        "slug": slug,
        "interval_months": int(interval_months),
        "reauth_password": password,
        "reauth_totp": totp,
    }).encode("utf-8")
    req = urllib.request.Request(
        endpoint,
        data=payload,
        method="POST",
        headers={
            "Authorization": f"Bearer {hub_api_key}",
            "Content-Type": "application/json",
            "Accept": "application/json",
        },
    )
    try:
        with urllib.request.urlopen(req, timeout=timeout) as resp:
            return json.loads(resp.read().decode("utf-8"))
    except urllib.error.HTTPError as exc:
        body = exc.read().decode("utf-8", errors="replace")
        raise RuntimeError(f"Hub rejected rotation ({exc.code}): {body}") from exc

# ===== SNAPSMACK EOF =====
