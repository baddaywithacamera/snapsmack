"""Authorize the reviewed SS-1615 PROX VOX host upgrade and a read-only rehearsal.

# SNAPSMACK_EOF_HEADER
# Last non-empty line must be the canonical SNAPSMACK EOF marker.
"""
import argparse
import ctypes
import hashlib
import json
import os
from pathlib import Path
import queue
import re
import threading
from threading import Lock
from time import monotonic
import tkinter as tk
import urllib.error
from tkinter import ttk

from proxvox.audit import AuditBuffer
from proxvox.container_read import ContainerReadBroker, ContainerTarget, DatabaseTarget
from proxvox.file_write_client import ScopedFileWriter
from proxvox import fleet_file_repair
from proxvox.fleet_release import VERSION as FLEET_VERSION, run_fleet_release
from proxvox.host_guard import machine_guid
from proxvox.launcher_signals import ACTIONS, LauncherSignals, pending_operation_id
from proxvox.pending_files import load_pending_files, run_pending_file
from proxvox.root_read import RootReadBroker
from proxvox.broker import Refused
from proxvox.session_access import run_request, start_local_listener
from proxvox.write_client import WriteClient

ROOT = Path(os.environ.get("PROXVOX_STAGE_DIR", str(Path(__file__).resolve().parent)))
PVE_HOST = "192.168.1.10"
PVE_CERT = "debec00ae597023b601cca7e7316ba1ff0dca8cfe6446a478b47d34a9ba4a925"
HOST_PATH = "/usr/local/sbin/"
WINDOW_TITLE = "Authorize PROX VOX"
OLD_WRITER = "aedb64d94a21caaa09668685d639c87db3200d9d18e0778cbd53d09f1d485f1d"
FIVE_HOUR_WRITER = "18aa8c284eb9bbf5e64c6fa59323929f00bd3f7248ef107949e967e319e0712b"
FLEET_WRITER = "a0b05f03a0b71afc2dd97341dd86ab93ec708e069d2d77837dd7f8847b533ae4"

#: The merged stable-session writer, dev 0f619021. What SHOULD be installed.
#:
#: FIVE_HOUR_WRITER above is what IS installed, and it keys its write-session
#: record by sha256(ticket). A Proxmox ticket lives 7200 seconds, so the first
#: renewal at about 1h55m pointed the lookup at a filename that had never been
#: written and the host refused every call after it. The advertised five hours
#: really ended in under two.
STABLE_SESSION_WRITER = \
    "7d292d0b3ac1f65b0f435a0d89eaedc8259a14445689435f9a36ffc3e86af412"

#: Every writer this launcher will upgrade FROM. Codex found why this has to
#: be a set (room 9457): prepare() compared the live hash against exactly two
#: values, the one wanted and one accepted predecessor, so a host sitting on
#: any other reviewed writer was refused with "the installed host files differ
#: from the reviewed pins" -- and the only install that mattered, the five-hour
#: one on CT101, is exactly such a host. Swapping the writer alone would have
#: left the form unable to start.
#:
#: IT IS A SET OF KNOWN REVIEWED HASHES AND NOT A WILDCARD. An unrecognised
#: writer is still refused, because "upgrade from whatever is there" would
#: install over a file nobody has reviewed.
PRE_TRANSACTION_WRITER = "eeaf7a2d27208c35a1658b155ad130e4ec4a603eefc89291231f6c9e56f9d3d5"

#: SS-1615, the executor: the stable-session writer plus run-command (any
#: command as root, host or container, under the TOTP session; Sean 14 Dec,
#: PM room 17465). What SHOULD be installed now. The stable-session writer
#: above becomes a reviewed predecessor this launcher upgrades FROM, inside
#: the next session Sean authorizes -- the same path that installed it.
EXECUTOR_WRITER = \
    "5a881932b3d3694cbb9fea574c76f7bbd9433b1415d025a9a5fb606cd11b8439"
UPGRADABLE_WRITERS = (OLD_WRITER, FIVE_HOUR_WRITER, FLEET_WRITER, PRE_TRANSACTION_WRITER,
                      STABLE_SESSION_WRITER)

PACKAGE = (
    ("proxvox-pymysql.whl", "proxvox-pymysql.whl",
     "e169bed906168fffd0088925f45b3df024c2775c6fd128da0df773d47c458840", ("-",)),
    ("proxvox_database.py", "proxvox_database.py",
     "f30fb09b01eb573d138606c87b161cb4b56a5143b9e92a43c7d99f596e9e57af", ("-", "e04c639235c578cdd3767d21bb20b4208b865bc7f062fd438c84f204fd8702ff")),
    ("proxvox_writer.py", "proxvox-writer",
     EXECUTOR_WRITER, UPGRADABLE_WRITERS),
)
HOST_CHECK_TIMEOUT_SECONDS = 360


class HostCheckError(RuntimeError):
    """A locally authored preflight failure safe to display to the owner."""


SITE_ROOT = "/var/www/sites/baddaywithacamera.ca"
PUBLICATION_ROOT = "/var/www/snapsmack.ca/"
PUBLICATION_PAGES = ("wotcha.php", "tool-snap-slapper.php", "faq-tools.php",
                     "includes/header.php", "index.php")


def digest(data):
    return hashlib.sha256(data).hexdigest()


def current_hash(reader, path):
    try:
        value = reader.read_file(path)
    except Exception as error:
        if "No such file or directory" in str(error):
            return "-"
        raise
    if isinstance(value, dict):
        return value.get("sha256")
    return digest(value)


def prepare(reader):
    """What has to be written to bring the host to the reviewed package.

    `accepted` is now a TUPLE of prior hashes rather than a single one, which
    is Codex's finding in room 9457. The old form compared the live hash
    against exactly two values and refused anything else as "the installed
    host files differ from the reviewed pins" -- and the host that matters,
    CT101 on the five-hour ticket-keyed writer, is exactly such a host. The
    install would have stopped dead on the only machine it was for.

    THE FLEET-WRITER SKIP IS GONE, and that is a behaviour change worth
    naming rather than burying. It used to `continue` when the live writer was
    FLEET_WRITER, treating that host as already done. That was right while
    FLEET_WRITER was a reviewed destination; it is wrong now, because a host
    on the fleet writer still has the ticket-keyed session fault and still
    needs replacing. FLEET_WRITER moved into UPGRADABLE_WRITERS instead, so
    such a host is upgraded rather than skipped.
    """
    pending = []
    for local, remote, wanted, accepted in PACKAGE:
        data = (ROOT / local).read_bytes()
        if digest(data) != wanted:
            raise HostCheckError("The staged package does not match the reviewed hashes.")
        path = HOST_PATH + remote
        live = current_hash(reader, path)
        if live == wanted:
            continue
        if live not in accepted:
            raise HostCheckError(
                "The installed %s is not a reviewed revision this launcher "
                "will upgrade from, so nothing is written. Installed %s; it "
                "must be one of %s, or already %s."
                % (remote, live, ", ".join(accepted), wanted))
        pending.append((path, wanted, live, data))
    return pending


def upgrades_in_session(pending):
    """The pending items this form can install INSIDE a session it opens.

    THE DEADLOCK THIS EXISTS TO BREAK, and I built it with the pin an hour
    ago. Both callers of prepare() used to refuse to authorize while ANYTHING
    was pending: "the five-hour host update must be installed before you enter
    credentials." That was true while the pending item was a file the old
    writer could not install. It stopped being true the moment the wanted
    writer became the stable-session one, because then the pending item IS the
    upgrade -- and installing it needs an authorized session, which the refusal
    prevents. Authorize is blocked on the install; the install is blocked on
    authorize. The form would not have started on CT101.

    Codex's compatibility pass could not have caught it: he exercised
    prepare() and fleet_sites() directly, and this is about what check_host()
    and authorize() DO with prepare()'s answer.

    So the writer is separated out. A pending writer whose live hash is a
    reviewed predecessor is work for the session; anything else still blocks,
    because a dependency the old writer cannot place is a genuine stop and the
    operator should not be asked for a code that cannot be used.
    """
    upgradable, blocking = [], []
    for item in pending:
        path, wanted, live, _data = item
        if path == HOST_PATH + "proxvox-writer" and live in UPGRADABLE_WRITERS:
            upgradable.append(item)
        else:
            blocking.append(item)
    return upgradable, blocking


#: What the operator is told before spending a code on the switchover.
#:
#: THE PM'S RULING (room 9468) IS THE SPEC FOR THIS STRING: two prompts are
#: accepted for the ONE-TIME switchover only, and "the notice has to say
#: plainly that this extra prompt happens once, ever." My first version said
#: what to click and not that it was a one-off, which reads like the new
#: normal -- exactly the impression that would make a 24-hour window feel
#: like a worse deal than the five-hour one it replaces.
#:
#: IT LIVES HERE, AND IN report_preflight RATHER THAN THE FORM, so a test can
#: read it. The notice was inside check_host(), which is nested in a tkinter
#: function and unreachable from a test -- so the one sentence the ruling is
#: specifically about was the one sentence nothing could check.
#:
#: Plain, no metaphor, the answer first. Sean reads these standing at a dialog
#: deciding whether to type a code.
SWITCHOVER_NOTICE = (
    "THIS HAPPENS ONCE, EVER. The host writer is replaced during this "
    "session, and replacing it ends the session that did it, so today needs "
    "two codes: authorize now, choose Enable 24-hour sessions, then authorize "
    "once more. That second code opens the first real 24-hour window. From "
    "tomorrow on it is one code for a whole day, and you will not see this "
    "message again."
)


def report_preflight(reader, emit):
    """The upgradable items, or None when the operator must NOT be asked.

    THE GUARD ITSELF LIVES HERE, and two mutants are the reason. With only
    preflight() extracted, `if refusal:` still sat in each caller -- and
    replacing either with `if False:` left every test green, because
    check_host() is nested inside a tkinter function and cannot be executed at
    all. A guard in unreachable code is a guard nobody can hold.

    So the callers keep one line each: `if report_preflight(...) is None:
    return`. There is nothing left in the unreachable scope to get wrong.

    None RATHER THAN False, deliberately. An empty list is a real answer --
    nothing pending, carry on -- and `if not upgradable` would have treated
    that as a refusal and stopped a host that was already up to date.
    """
    upgradable, refusal = preflight(reader)
    if refusal:
        emit(refusal)
        return None
    if upgradable:
        emit(SWITCHOVER_NOTICE)
    return upgradable


def preflight(reader):
    """(upgradable, refusal) -- the whole decision, in one testable place.

    BOTH CALLERS USED TO MAKE THIS DECISION THEMSELVES, and two mutants
    showed what that cost. Replacing `if blocking:` with `if False:` in
    check_host() and again in authorize() left every test green, because the
    tests asserted that upgrades_in_session was CALLED and never that its
    answer was acted on. The same mistake as prepare() an hour earlier:
    checking that a guard is written rather than that it works.

    check_host() is nested inside a tkinter function and cannot be executed
    from a test at all, so "write a test for it" was not available. Moving the
    decision out here is what makes it reachable -- the callers keep only
    `if refusal: report; return`, which is small enough to read and has
    nothing left to get wrong.

    A refusal is a SENTENCE FOR THE OPERATOR, not a flag. They are standing at
    a dialog deciding whether to type a code, and "a host file this form
    cannot install must be placed first" plus the path tells them what to do;
    True would not.
    """
    upgradable, blocking = upgrades_in_session(prepare(reader))
    if blocking:
        return upgradable, (
            "A host file this form cannot install must be placed first: "
            + ", ".join(path for path, _w, _l, _d in blocking))
    return upgradable, None


def fleet_writer_package():
    path = ROOT / "proxvox-fleet-writer.py"
    if not path.is_file():
        return None
    content = path.read_bytes()
    if digest(content) != FLEET_WRITER:
        raise HostCheckError("The PROX VOX fleet update files do not match the reviewed package.")
    return content


def fleet_sites(reader, writer, client):
    """The 23 sites the HOST says it will update, asked rather than inferred.

    A REGRESSION I ALMOST SHIPPED, found while re-pinning prepare() and worth
    the whole comment. This used to swap FLEET_WRITER in over the five-hour
    writer and then REFUSE unless the installed file hashed to FLEET_WRITER.
    Once the stable-session writer is installed that check fails: the live
    hash is neither five-hour nor fleet, the swap is skipped, and the next
    line raises "the host could not verify its fleet update support". The
    fleet update path would have broken the moment the window was fixed, on
    Sean's host, after an install he had just approved.

    THE MERGED WRITER ALREADY DOES THIS JOB, measured rather than assumed:
    proxvox_writer.py declares FLEET_RELEASE 0.7.1009D and 23 FLEET_SITES and
    returns them under "signed_release" from scope(). FLEET_VERSION here is
    0.7.1009D too. So the stable-session writer subsumes the fleet writer, and
    insisting on the fleet writer's hash asked the wrong question.

    SO THE FILE-HASH CHECK IS GONE AND THE SCOPE CHECK STAYS. The scope check
    below is the one that was always load-bearing -- it asks the host what it
    will do and verifies the answer, rather than inferring capability from the
    identity of a file. A host whose writer cannot answer fails it, whichever
    writer is installed, and a host on an older writer that CAN answer is not
    refused for having the wrong hash.

    The swap-in-place is kept for the five-hour writer, because a host still
    on it has no fleet support at all and this is the only way it gets any
    without a second authorisation.
    """
    path = HOST_PATH + "proxvox-writer"
    live = current_hash(reader, path)
    if live == FIVE_HOUR_WRITER:
        content = fleet_writer_package()
        if content is None:
            raise RuntimeError("The reviewed fleet update files are unavailable.")
        grant = client.mint_file_grant(target="host", path=path, sha256=FLEET_WRITER)
        try:
            writer.put_file("host", path, content, grant, live)
        except Exception:
            if current_hash(reader, path) != FLEET_WRITER:
                raise
    scope = writer.scope().get("signed_release", {})
    sites = scope.get("sites")
    if (scope.get("version") != FLEET_VERSION or not isinstance(sites, list)
            or len(sites) != 23 or any(not isinstance(site, str) for site in sites)
            or len(set(sites)) != len(sites)):
        raise RuntimeError("The host could not verify the approved 23-site update scope.")
    return sites


def publication_plan(manifest_sha256, reader):
    manifest = (ROOT / "publications-homepage-preflight.json").read_bytes()
    if digest(manifest) != manifest_sha256:
        raise RuntimeError("Publication manifest changed after review.")
    canonical = Path(os.environ["PROXVOX_SITE_CHECKOUT"]).resolve(strict=True)
    planned = []
    seen = set()
    for item in json.loads(manifest):
        path = item["path"]
        name = path.removeprefix(PUBLICATION_ROOT)
        if (path != PUBLICATION_ROOT + name or name in seen
                or (name not in PUBLICATION_PAGES
                    and not re.fullmatch(r"img/[\w-]+(?:\.[\w-]+)+", name))):
            raise RuntimeError("Unexpected publication path.")
        seen.add(name)
        local = (canonical / name).resolve(strict=True)
        if not local.is_relative_to(canonical):
            raise RuntimeError("Local publication file is outside the checkout.")
        content = local.read_bytes()
        wanted = item["new_sha256"]
        expected = item["expected_sha256"]
        if digest(content) != wanted or len(content) > 8 * 1024 * 1024:
            raise RuntimeError(f"Canonical file changed or exceeds the writer limit: {name}")
        try:
            live = digest(reader.read_file(path, vmid=101))
        except Exception as error:
            if "No such file or directory" not in str(error):
                raise
            live = "-"
        if live != expected:
            raise RuntimeError(f"The live file changed since review: {name}")
        planned.append((path, content, expected, wanted))
    page_order = tuple(path.removeprefix(PUBLICATION_ROOT)
                       for path, *_ in planned if not path.startswith(PUBLICATION_ROOT + "img/"))
    if not page_order or page_order != tuple(name for name in PUBLICATION_PAGES if name in seen):
        raise RuntimeError("Publication manifest is empty or out of order.")
    if any(path.startswith(PUBLICATION_ROOT + "img/") for path, *_ in planned[-len(page_order):]):
        raise RuntimeError("Publish image dependencies before their pages.")
    return planned


def publish_pages(reader, writer, client, planned, publish):
    completed = 0
    for path, content, expected, wanted in planned:
        name = path.removeprefix(PUBLICATION_ROOT)
        publish(f"Publishing {name} ({completed + 1} of {len(planned)})…")
        grant = client.mint_file_grant(target="101", path=path, sha256=wanted)
        result = writer.put_file("101", path, content, grant, expected)
        if (result.get("verified") is not True or result.get("sha256_after") != wanted
                or digest(reader.read_file(path, vmid=101)) != wanted):
            raise RuntimeError(f"Readback failed for {name}.")
        completed += 1
        publish(f"Verified {name} ({completed} of {len(planned)}).")
    return completed


def site_read_sql(audit, database, sql, params):
    target = ContainerTarget("ct102", "192.168.1.12", "proxvox-ro", "ct102_ssh", (SITE_ROOT,))
    site = ContainerReadBroker([target], DatabaseTarget("192.168.1.20", "proxvox_ro"), audit)
    return site.select("ct102", database, sql, params)


def authorize(user, password, otp, publish, retain):
    audit = AuditBuffer(str(ROOT.parent / "audit-buffer.jsonl"))
    reader = RootReadBroker(PVE_HOST, "proxvox-root-ro", audit)
    writer = ScopedFileWriter(PVE_HOST, audit, str(Path.home() / ".ssh" / "snapsmack-proxvox-writer-ed25519"))
    client = None
    retained = False
    phase = "preflight"
    try:
        # A PENDING WRITER UPGRADE NO LONGER BLOCKS AUTHORIZATION, because it
        # is the thing the session is for. Only a pending item this form
        # cannot place inside a session still stops here.
        if report_preflight(reader, publish) is None:
            return
        if user not in writer.scope().get("owner_users", []):
            publish("The installed writer does not accept this account. Wait for confirmation.")
            return
        phase = "owner authorization"
        publish("Verifying the account password and authenticator code…")
        guid = machine_guid()
        client = WriteClient(f"https://{PVE_HOST}:8006", audit, guid, actual_guid=guid,
                             certificate_sha256=PVE_CERT, host_writer=writer)
        client.install_dir = str(ROOT.parent)
        client.authorize(user, password, otp, timeout=25)
        password = otp = ""
        retain(client, reader, writer)
        retained = True
        publish("Session authorized. PROX VOX can use this window while it stays open.")
    except Exception as error:
        reason = str(error)
        if phase == "owner authorization" and reason == "the host could not complete Proxmox TOTP verification":
            publish("The host could not reach Proxmox securely. Your code was not checked. Do not retry.")
        elif phase == "owner authorization" and "TFA challenge" in reason:
            publish("Proxmox did not return an authenticator challenge for this account.")
        elif phase == "owner authorization" and isinstance(error, urllib.error.HTTPError) and error.code == 401:
            publish("Proxmox rejected the account login before checking the code.")
        elif phase == "owner authorization" and reason == "Proxmox rejected the TOTP challenge":
            publish("Proxmox rejected the authenticator challenge. Check the host result before retrying.")
        else:
            publish(f"Stopped during {phase} ({type(error).__name__}). Check the host result before retrying.")
    finally:
        password = otp = ""
        if client is not None and not retained:
            try:
                client.revoke("PROX VOX form finished")
            except Exception:
                publish("Could not confirm session revocation. Check the host audit.")


def activate_existing_form():
    from ctypes import wintypes

    user32 = ctypes.WinDLL("user32", use_last_error=True)
    find_window = user32.FindWindowW
    find_window.argtypes = (wintypes.LPCWSTR, wintypes.LPCWSTR)
    find_window.restype = wintypes.HWND
    window = find_window("TkTopLevel", WINDOW_TITLE)
    if window:
        show_window = user32.ShowWindow
        show_window.argtypes = (wintypes.HWND, ctypes.c_int)
        show_window.restype = wintypes.BOOL
        show_window(window, 9)  # SW_RESTORE
        foreground = user32.SetForegroundWindow
        foreground.argtypes = (wintypes.HWND,)
        foreground.restype = wintypes.BOOL
        foreground(window)


def main(argv=None):
    parser = argparse.ArgumentParser()
    parser.add_argument("--select")
    parser.add_argument("--pending-file-sha256", action="append", default=[])
    args = parser.parse_args(argv)
    try:
        pending = load_pending_files(ROOT, args.pending_file_sha256)
    except (OSError, ValueError) as error:
        parser.error(str(error))
    action = args.select
    if action and action not in (*ACTIONS, *pending):
        parser.error("Unknown or unapproved operation selection.")
    signals = LauncherSignals(pending=[pending_operation_id(name) for name in pending])
    try:
        if action:
            signals.select(action)
        if signals.already_open:
            activate_existing_form()
            return
        run_form(signals, pending)
    finally:
        signals.close()


def run_form(signals, pending=None):
    pending = pending or {}
    pending_completed = set()
    window = tk.Tk()
    publication_sha = os.environ.get("PROXVOX_PUBLICATION_SHA256")
    window.title(WINDOW_TITLE)
    window.geometry("645x470")
    events = queue.SimpleQueue()
    panel = ttk.Frame(window, padding=24)
    panel.pack(fill="both", expand=True)
    ttk.Label(panel, text="PROX VOX", font=("Segoe UI", 15, "bold")).pack(anchor="w", pady=(0, 10))
    ttk.Label(panel, text="Authorize once, then choose the actions you want to run.",
              wraplength=585).pack(anchor="w")
    form = ttk.Frame(panel)
    form.pack(fill="x", pady=12)
    account = "proxvox@pve"
    ttk.Label(form, text="Proxmox account").grid(row=0, column=0, sticky="w", pady=5, padx=(0, 12))
    ttk.Label(form, text=account).grid(row=0, column=1, sticky="w")
    password = tk.StringVar()
    otp = tk.StringVar()
    entries = []
    for row, (label, variable) in enumerate((
        ("Password", password),
        ("Current authenticator code", otp),
    ), start=1):
        ttk.Label(form, text=label).grid(row=row, column=0, sticky="w", pady=5, padx=(0, 12))
        entry = ttk.Entry(form, textvariable=variable, show="*", state="disabled")
        entry.grid(row=row, column=1, sticky="ew")
        entries.append(entry)
    form.columnconfigure(1, weight=1)
    status = tk.StringVar(value="Checking the installed host files…")
    remaining = tk.StringVar(value="No active session")
    # The local channel agents use. It used to be able to die while the
    # window stayed open, with nothing on screen; its state is shown now.
    channel_state = tk.StringVar(value="")
    channel = None
    host_ready = False
    host_check_id = 0
    host_check_deadline = None
    publication_ready = False
    fleet_ready = False
    selected_action = None
    running = False
    publication_complete = False
    fleet_complete = False
    repair_complete = False
    writer_complete = False
    session = None
    access_guard = Lock()

    def access_session(request):
        if not access_guard.acquire(blocking=False):
            raise Refused("A PROX VOX operation is already running.")
        try:
            current = session
            if running or current is None:
                raise Refused("An idle, authorized PROX VOX window is required.")
            return run_request(current, request, lambda *args: site_read_sql(current[0].audit, *args))
        finally:
            access_guard.release()

    def start():
        nonlocal running
        if running or button.instate(["disabled"]):
            return
        code = otp.get().strip()
        secret = password.get()
        if not secret or len(code) != 6 or not code.isascii() or not code.isdigit():
            status.set("Enter the account password and a current six-digit code.")
            return
        password.set("")
        otp.set("")
        button.state(["disabled"])
        for entry in entries:
            entry.state(["disabled"])
        running = True

        def work():
            try:
                authorize(account, secret, code, events.put,
                          retain=lambda *context: events.put(("session", context)))
            finally:
                events.put(None)

        threading.Thread(target=work, daemon=True).start()

    def poll():
        nonlocal host_ready, host_check_deadline, publication_ready, fleet_ready, running
        nonlocal publication_complete, fleet_complete, repair_complete, writer_complete, selected_action, session
        info = channel.status() if channel is not None else None
        if isinstance(info, dict):
            if not info["alive"]:
                channel_state.set("Local agent channel STOPPED. Close and reopen this window.")
            elif info["restarts"]:
                channel_state.set("Local agent channel restarted %d time(s); last error %s."
                                  % (info["restarts"], info["last_error"]))
            else:
                channel_state.set("Local agent channel open.")
        if host_check_deadline is not None and monotonic() >= host_check_deadline:
            host_check_deadline = None
            status.set("The host check timed out. Retry the host check.")
        while not events.empty():
            item = events.get()
            if isinstance(item, tuple) and item[0] == "host-check-result":
                _, attempt, message, ready, publish_ready, update_ready = item
                if host_check_deadline is None or attempt != host_check_id:
                    continue
                host_check_deadline = None
                status.set(message)
                if ready:
                    host_ready = True
                    publication_ready = publish_ready
                    fleet_ready = update_ready
                    entries[0].state(["!disabled"])
                    entries[0].focus_set()
            elif isinstance(item, tuple) and item[0] == "session":
                session = item[1]
            elif item == "publication complete":
                publication_complete = True
            elif item == "fleet complete":
                fleet_complete = True
            elif item == "repair complete":
                repair_complete = True
            elif item == "writer complete":
                writer_complete = True
            elif isinstance(item, tuple) and item[0] == "pending complete":
                pending_completed.add(item[1])
            elif isinstance(item, tuple) and item[0] == "end":
                session = None
                remaining.set("No active session")
                status.set("PROX VOX session ended." if item[1] else "Could not confirm host revocation.")
                running = False
                if item[1] and item[2]:
                    window.destroy()
                    return
            elif item is None:
                running = False
            else:
                status.set(item)
        seconds = session[0].seconds_remaining() if session else 0
        if session and seconds == 0:
            session = None
            remaining.set("The PROX VOX session expired.")
        elif seconds:
            hours, remainder = divmod(seconds, 3600)
            minutes, seconds = divmod(remainder, 60)
            remaining.set(f"Session remaining {hours:02}:{minutes:02}:{seconds:02}")
        authorization_state = ["!disabled"] if host_ready and not running and not session else ["disabled"]
        button.state(authorization_state)
        retry_check.state(["disabled"] if host_check_deadline is not None or host_ready else ["!disabled"])
        cancel_check.state(["!disabled"] if host_check_deadline is not None else ["disabled"])
        for entry in entries:
            entry.state(authorization_state)
        state = ["!disabled"] if session and not running else ["disabled"]
        publish_action.state(state if publication_ready and not publication_complete else ["disabled"])
        fleet_action.state(state if fleet_ready and not fleet_complete else ["disabled"])
        repair_action.state(state if fleet_ready and not repair_complete else ["disabled"])
        writer_action.state(state if fleet_ready and not writer_complete else ["disabled"])
        end_action.state(state)
        for action, action_button in pending_buttons.items():
            action_button.state(state if action not in pending_completed else ["disabled"])
        for action in signals.selections():
            selected_action = action
        if selected_action == "publish" and host_ready and not publication_ready:
            status.set("There is no verified publication available in this PROX VOX window.")
            selected_action = None
        if selected_action in ("signed-release", "restore-updater") and host_ready and not fleet_ready:
            status.set("There is no verified fleet update available in this PROX VOX window.")
            selected_action = None
        if selected_action and session and not running:
            action_button = {"publish": publish_action,
                             "signed-release": fleet_action, "restore-updater": repair_action,
                             **pending_buttons}.get(selected_action)
            if action_button is not None and not action_button.instate(["disabled"]):
                action_button.focus_set()
            selected_action = None
        window.after(150, poll)

    def use_session(end=False, close=False, publish_site=False, update_fleet=False,
                    repair_spokes=False, install_writer=False, pending_action=None):
        nonlocal running
        if running:
            return
        if session is None:
            if close:
                window.destroy()
            return
        if publish_site and (not publication_ready or publication_complete):
            return
        if update_fleet and (not fleet_ready or fleet_complete):
            return
        if repair_spokes and (not fleet_ready or repair_complete):
            return
        if install_writer and (not fleet_ready or writer_complete):
            return
        if pending_action is not None and (pending_action not in pending or pending_action in pending_completed):
            return
        if not access_guard.acquire(blocking=False):
            status.set("A PROX VOX operation is already running.")
            return
        client, reader, writer = session
        running = True

        def work():
            try:
                if end:
                    client.revoke("Owner ended PROX VOX session")
                    events.put(("end", True, close))
                elif pending_action is not None:
                    operation = pending[pending_action]
                    run_pending_file(operation, os.environ["PROXVOX_SITE_CHECKOUT"], reader, writer, client)
                    events.put(f"Verified {operation.label}. The session is still open.")
                    events.put(("pending complete", pending_action))
                elif publish_site:
                    plan = publication_plan(publication_sha, reader)
                    count = publish_pages(reader, writer, client, plan, events.put)
                    events.put(f"Published and verified {count} files.")
                    events.put("publication complete")
                elif update_fleet:
                    events.put("Checking host update support…")
                    sites = fleet_sites(reader, writer, client)
                    events.put("writer complete")
                    count = run_fleet_release(client, sites, events.put)
                    events.put(f"Verified {count} sites on {FLEET_VERSION}. The session is still open.")
                    events.put("fleet complete")
                elif repair_spokes or install_writer:
                    events.put("Checking the 24-hour host writer…")
                    fleet_sites(reader, writer, client)
                    events.put("writer complete")
                    if repair_spokes:
                        events.put("Checking the 23 installed updater files…")
                        plan = fleet_file_repair.preflight(reader, fleet_file_repair.package())
                        count = fleet_file_repair.restore(client, reader, writer, plan, events.put)
                        events.put(f"Verified {count} files. Run Update from the hub.")
                        events.put("repair complete")
                    else:
                        events.put("24-hour sessions are enabled for future authorizations.")
            except Exception as error:
                if end:
                    events.put(("end", False, close))
                elif pending_action is not None:
                    events.put("The pending operation stopped. Check the reviewed file and live hash.")
                elif publish_site:
                    events.put("Publication stopped. Check the reviewed manifest and live file hashes.")
                elif update_fleet:
                    events.put(f"Fleet update stopped. {error}")
                else:
                    events.put(f"PROX VOX stopped. {error}")
            finally:
                access_guard.release()
                if not end:
                    events.put(None)

        threading.Thread(target=work, daemon=True).start()

    def check_host(attempt):
        message = "Ready for the owner to authorize."
        ready = publish_ready = update_ready = False
        notes = []
        try:
            audit = AuditBuffer(str(ROOT.parent / "audit-buffer.jsonl"))
            reader = RootReadBroker(PVE_HOST, "proxvox-root-ro", audit)
            if report_preflight(reader, notes.append) is None:
                message = notes[-1]
            else:
                if publication_sha:
                    try:
                        publication_plan(publication_sha, reader)
                    except (RuntimeError, OSError):
                        pass
                    else:
                        publish_ready = True
                ready = True
                try:
                    update_ready = fleet_writer_package() is not None
                except HostCheckError as error:
                    message = f"Ready to authorize. Fleet update unavailable. {error}"
                except PermissionError:
                    message = "Ready to authorize. Fleet update unavailable because its package cannot be read."
                except OSError as error:
                    message = f"Ready to authorize. Fleet update package check failed ({type(error).__name__})."
        except HostCheckError as error:
            message = str(error)
        except TimeoutError:
            message = "The host check timed out. Retry the host check."
        except PermissionError:
            message = "The host check could not read a required file or credential. Retry after access is restored."
        except Refused as error:
            if isinstance(error.__cause__, TimeoutError):
                message = "The host check timed out. Retry the host check."
            else:
                message = "The host read broker refused the preflight check. Check the local PROX VOX audit."
        except Exception as error:
            message = f"The host check failed ({type(error).__name__}). Retry the host check."
        events.put(("host-check-result", attempt, message, ready, publish_ready, update_ready))

    def start_host_check():
        nonlocal host_check_id, host_check_deadline
        if host_check_deadline is not None or host_ready:
            return
        host_check_id += 1
        attempt = host_check_id
        host_check_deadline = monotonic() + HOST_CHECK_TIMEOUT_SECONDS
        retry_check.state(["disabled"])
        cancel_check.state(["!disabled"])
        status.set("Checking the installed host files...")
        try:
            threading.Thread(target=lambda: check_host(attempt), daemon=True).start()
        except RuntimeError:
            events.put(("host-check-result", attempt, "Could not start the host check. Retry the host check.",
                        False, False, False))

    def cancel_host_check():
        nonlocal host_check_deadline
        if host_check_deadline is None:
            return
        host_check_deadline = None
        cancel_check.state(["disabled"])
        retry_check.state(["!disabled"])
        status.set("Host check cancelled. Retry the host check when you are ready.")

    actions = ttk.Frame(panel)
    actions.pack(anchor="w")
    button = ttk.Button(actions, text="Authorize", command=start, state="disabled")
    button.pack(side="left")
    retry_check = ttk.Button(actions, text="Retry host check", command=start_host_check, state="disabled")
    retry_check.pack(side="left", padx=(8, 8))
    cancel_check = ttk.Button(actions, text="Cancel host check", command=cancel_host_check, state="disabled")
    cancel_check.pack(side="left", padx=(0, 8))
    publish_action = ttk.Button(actions, text="Publish SnapSmack.ca",
                                command=lambda: use_session(publish_site=True), state="disabled")
    if publication_sha:
        publish_action.pack(side="left", padx=(0, 8))
    end_action = ttk.Button(actions, text="End session", command=lambda: use_session(end=True), state="disabled")
    end_action.pack(side="left")
    fleet_action = ttk.Button(panel, text=f"Resume 23 site updates to {FLEET_VERSION}",
                              command=lambda: use_session(update_fleet=True), state="disabled")
    repair_action = ttk.Button(panel, text="Restore updater on 23 sites",
                               command=lambda: use_session(repair_spokes=True), state="disabled")
    writer_action = ttk.Button(panel, text="Enable 24-hour sessions",
                               command=lambda: use_session(install_writer=True), state="disabled")
    if (ROOT / "proxvox-fleet-writer.py").is_file():
        fleet_action.pack(anchor="w", pady=(8, 0))
        repair_action.pack(anchor="w", pady=(5, 0))
        writer_action.pack(anchor="w", pady=(5, 0))
    pending_buttons = {}
    for action, operation in pending.items():
        action_button = ttk.Button(panel, text=operation.label,
                                   command=lambda name=action: use_session(pending_action=name),
                                   state="disabled")
        action_button.pack(anchor="w", pady=(5, 0))
        pending_buttons[action] = action_button
    ttk.Label(panel, textvariable=remaining).pack(anchor="w", pady=(10, 0))
    ttk.Label(panel, textvariable=status, wraplength=585).pack(anchor="w", pady=12)
    ttk.Label(panel, textvariable=channel_state, wraplength=585).pack(anchor="w")
    window.protocol("WM_DELETE_WINDOW", lambda: status.set("Please wait for the authorized operation to finish.")
                    if running else use_session(end=True, close=True))
    channel = start_local_listener(access_session)
    start_host_check()
    poll()
    window.mainloop()


if __name__ == "__main__":
    main()

# ===== SNAPSMACK EOF =====
