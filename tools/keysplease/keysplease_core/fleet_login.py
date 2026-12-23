"""Fleet private login address generator, KeePassXC writer, and hub rotation client (SS-1875)."""

from __future__ import annotations

import json
import secrets
import shutil
import subprocess
import urllib.error
import urllib.request

# SS-2094: the same words, in the same order, as
# snapsmack_login_suggestion_words() in core/login-address.php. A test in
# tools/keysplease/tests/ compares the two lists.
SUGGESTION_WORDS = (
    "acorn", "amber", "anchor", "apron", "attic", "badge", "bagel", "banjo", "barn", "basil",
    "basket", "beach", "beam", "bean", "bear", "bell", "bench", "berry", "bird", "boat", "bold",
    "bolt", "book", "boot", "bowl", "brave", "brick", "bridge", "bright", "brisk", "brook",
    "broom", "bucket", "bugle", "bunny", "butter", "cabin", "cake", "calm", "camel", "candle",
    "canoe", "cape", "card", "carrot", "castle", "cedar", "chair", "chalk", "cheese", "cherry",
    "chess", "cider", "clever", "clock", "cloud", "clover", "coat", "comet", "cookie", "coral",
    "corn", "cotton", "cove", "cozy", "crane", "crayon", "creek", "crisp", "crow", "crown",
    "cup", "curly", "daisy", "deer", "desk", "dime", "dish", "dock", "drum", "duck", "dusty",
    "eager", "eagle", "early", "easel", "elm", "ember", "fancy", "fern", "ferry", "fig",
    "finch", "flag", "flute", "fog", "forest", "fox", "frog", "fuzzy", "garden", "gate",
    "gecko", "gentle", "ginger", "glad", "globe", "glove", "goat", "golden", "grand", "grape",
    "green", "gull", "happy", "harbor", "harp", "hat", "hazel", "hazy", "hedge", "heron",
    "hill", "honey", "hook", "horse", "igloo", "iris", "island", "ivy", "jam", "jar", "jelly",
    "jolly", "kayak", "keen", "kettle", "kind", "kite", "koala", "ladder", "lake", "lamp",
    "leaf", "lemon", "lily", "lime", "linen", "lively", "llama", "lucky", "maple", "marble",
    "meadow", "mellow", "melon", "merry", "mint", "misty", "mitten", "moon", "moose", "moss",
    "mouse", "muffin", "mug", "neat", "nest", "newt", "noble", "noodle", "oak", "oar", "oat",
    "ocean", "olive", "onion", "orange", "otter", "owl", "paddle", "panda", "paper", "parrot",
    "peach", "peanut", "pear", "pebble", "pecan", "pencil", "pepper", "piano", "pickle",
    "pillow", "pine", "plucky", "plum", "polite", "pond", "poppy", "potato", "proud", "quail",
    "quick", "quiet", "quilt", "rabbit", "radish", "raft", "rain", "rapid", "raven", "reed",
    "ribbon", "river", "robin", "rocket", "rose", "rosy", "royal", "rustic", "sail", "salmon",
    "sand", "scarf", "seal", "seed", "shiny", "shore", "silver", "sled", "sloth", "smooth",
    "snow", "snowy", "sock", "soft", "spoon", "spruce", "squash", "star", "stone", "stool",
    "straw", "sun", "sunny", "swan", "swift", "table", "teapot", "thyme", "tidy", "tiger",
    "tiny", "toast", "tomato", "towel", "trail", "tree", "trout", "tulip", "turnip", "turtle",
    "valley", "violet", "wagon", "walnut", "warm", "whale", "wheat", "willow", "window",
    "witty", "woolly", "wren", "yak", "yarn", "zebra", "zesty",
)


def generate_fleet_login_slug() -> str:
    """Two short everyday words and two digits joined by hyphens, e.g. otter-lamp-42.

    The same format as the hub's Generate button (SS-2094; it was 24 random
    characters). Picked with the secrets module.
    """
    first = secrets.choice(SUGGESTION_WORDS)
    second = secrets.choice(SUGGESTION_WORDS)
    while second == first:
        second = secrets.choice(SUGGESTION_WORDS)
    return f"{first}-{second}-{secrets.randbelow(100):02d}"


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
