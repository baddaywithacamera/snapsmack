"""The shared PROX VOX form runs two operations with one authorization.

# SNAPSMACK_EOF_HEADER
# Last non-empty line must be the canonical Python SNAPSMACK EOF marker.
"""

from pathlib import Path
import runpy
import subprocess
import sys
from types import SimpleNamespace
from unittest.mock import Mock
import uuid

import pytest


class Widget:
    def __init__(self, *args, **options):
        self.options = options
        self.disabled = options.get("state") == "disabled"

    def __getattr__(self, _name):
        return lambda *args, **options: None

    def state(self, flags):
        self.disabled = flags == ["disabled"]

    def instate(self, _flags):
        return self.disabled

    def press(self):
        assert not self.disabled
        self.options["command"]()


class Variable:
    def __init__(self, value=""):
        self.value = value

    def get(self):
        return self.value

    def set(self, value):
        self.value = value


class SynchronousThread:
    def __init__(self, *, target, daemon):
        self.target = target

    def start(self):
        self.target()


@pytest.mark.parametrize("scenario", ["revoke", "expire", "invalid_manifest", "retry_host_check", "hung_host_check", "cancel_host_check", "fleet_permission", "unreviewed_writer"])
def test_shared_form_preflights_and_reuses_session(monkeypatch, scenario):
    valid_manifest = scenario != "invalid_manifest"
    source = Path(__file__).resolve().parents[1]
    monkeypatch.syspath_prepend(str(source))
    run_form = runpy.run_path(str(source / "authorize_database_tools.pyw"))["run_form"]
    buttons, variables = {}, []
    preflight_failures = {
        "retry_host_check": "The host check timed out.",
        "hung_host_check": "The host check timed out.",
        "cancel_host_check": "Host check cancelled.",
        "unreviewed_writer": "The installed writer is not a reviewed revision.",
    }
    clock = Mock(return_value=0)
    deferred = []

    class HostCheckThread(SynchronousThread):
        def start(self):
            if scenario in ("hung_host_check", "cancel_host_check") and not deferred:
                deferred.append(self.target)
            else:
                super().start()


    def button(*args, **options):
        widget = Widget(*args, **options)
        buttons[options["text"]] = widget
        return widget

    def string_var(value=""):
        variable = Variable(value)
        variables.append(variable)
        return variable

    class Window(Widget):
        def after(self, _delay, callback):
            self.poll = callback

        def mainloop(self):
            assert "Preview The Artist" not in buttons
            if scenario in ("hung_host_check", "cancel_host_check"):
                assert buttons["Authorize"].disabled
                assert buttons["Retry host check"].disabled
                assert not buttons["Cancel host check"].disabled
                if scenario == "hung_host_check":
                    clock.return_value = run_form.__globals__["HOST_CHECK_TIMEOUT_SECONDS"]
                    self.poll()
                else:
                    buttons["Cancel host check"].press()
                assert buttons["Cancel host check"].disabled
            if scenario == "fleet_permission":
                assert not buttons["Authorize"].disabled
                assert "package cannot be read" in variables[2].get()
            if scenario in preflight_failures:
                assert buttons["Authorize"].disabled
                assert not buttons["Retry host check"].disabled
                assert preflight_failures[scenario] in variables[2].get()
                client.authorize.assert_not_called()
                buttons["Retry host check"].press()
                self.poll()
                assert buttons["Retry host check"].disabled
                assert not buttons["Authorize"].disabled
            if scenario in ("hung_host_check", "cancel_host_check"):
                deferred[0]()
                self.poll()
                assert not buttons["Authorize"].disabled
                assert variables[2].get() == "Ready for the owner to authorize."
            variables[0].set("fixture")
            variables[1].set("000000")
            buttons["Authorize"].press()
            self.poll()
            assert variables[0].get() == variables[1].get() == ""
            if scenario != "fleet_permission":
                buttons["Restore updater on 23 sites"].press()
                self.poll()
            assert buttons["Authorize"].disabled
            assert buttons["Restore updater on 23 sites"].disabled
            signals.selections.return_value = iter([approved])
            self.poll()
            pending_run.assert_not_called()
            buttons[operation.label].press()
            self.poll()
            assert buttons[operation.label].disabled
            signals.selections.return_value = iter(["publish"])
            self.poll()
            publish.assert_not_called()
            if valid_manifest:
                buttons["Publish SnapSmack.ca"].press()
                self.poll()
            else:
                assert "no verified publication" in variables[2].get()
            assert buttons["Publish SnapSmack.ca"].disabled
            if scenario == "expire":
                client.seconds_remaining.return_value = 0
            else:
                buttons["End session"].press()
            self.poll()
            assert buttons[operation.label].disabled
            assert not buttons["Authorize"].disabled
            if scenario == "expire":
                assert variables[3].get() == "The PROX VOX session expired."

    signals = SimpleNamespace(selections=Mock(return_value=()))
    operation = SimpleNamespace(label="Repair reviewed FAQ")
    approved = "pending-" + "a" * 64
    pending_run = Mock()
    monkeypatch.setenv("PROXVOX_SITE_CHECKOUT", "fixture-checkout")
    client, reader, writer = Mock(), Mock(), Mock()
    client.seconds_remaining.return_value = 18000
    writer.scope.return_value = {"owner_users": ["proxvox@pve"]}
    prepare_host = Mock(return_value=[])
    if scenario == "retry_host_check":
        prepare_host.side_effect = [TimeoutError("fixture host timeout"), [], []]
    if scenario == "unreviewed_writer":
        rejection = run_form.__globals__["HostCheckError"]("The installed writer is not a reviewed revision.")
        prepare_host.side_effect = [rejection, [], []]
    if scenario in ("hung_host_check", "cancel_host_check"):
        prepare_host.side_effect = [[], TimeoutError("late stale failure"), []]
    fleet_package = Mock(return_value=b"writer")
    if scenario == "fleet_permission":
        fleet_package.side_effect = [PermissionError("fixture file denied"), b"writer"]
    plan = Mock(return_value=[("fixture",)])
    if not valid_manifest:
        plan.side_effect = RuntimeError("fixture manifest is stale")
    publish = Mock(return_value=1)
    repair_flow = Mock()
    repair_flow.install.return_value = ["site.example"]
    repair_flow.package.return_value = b"helper"
    repair_flow.preflight.return_value = [("fixture",)]
    repair_flow.restore.return_value = 1
    monkeypatch.setenv("PROXVOX_PUBLICATION_SHA256", "fixture")
    for name, replacement in {
        "tk": SimpleNamespace(Tk=Window, StringVar=string_var),
        "ttk": SimpleNamespace(Frame=Widget, Label=Widget, Entry=Widget, Button=button),
        "threading": SimpleNamespace(Thread=HostCheckThread),
        "monotonic": clock,
        "AuditBuffer": Mock(),
        "RootReadBroker": Mock(return_value=reader),
        "ScopedFileWriter": Mock(return_value=writer),
        "WriteClient": Mock(return_value=client),
        "machine_guid": Mock(return_value="fixture"),
        "prepare": prepare_host,
        "publication_plan": plan,
        "publish_pages": publish,
        "run_pending_file": pending_run,
        "start_local_listener": Mock(),
        "fleet_writer_package": fleet_package,
        "fleet_sites": repair_flow.install,
        "fleet_file_repair": repair_flow,
    }.items():
        monkeypatch.setitem(run_form.__globals__, name, replacement)
    run_form(signals, {approved: operation})

    pending_run.assert_called_once_with(operation, "fixture-checkout", reader, writer, client)
    client.authorize.assert_called_once_with("proxvox@pve", "fixture", "000000", timeout=25)
    if scenario == "fleet_permission":
        assert not repair_flow.mock_calls
    else:
        assert [item[0] for item in repair_flow.mock_calls] == ["install", "package", "preflight", "restore"]
        assert repair_flow.install.call_args.args == (reader, writer, client)
        assert repair_flow.restore.call_args.args[:4] == (client, reader, writer, [("fixture",)])
    if valid_manifest:
        assert publish.call_args.args[:4] == (reader, writer, client, [("fixture",)])
        assert plan.call_count == 2
    else:
        publish.assert_not_called()
        plan.assert_called_once_with("fixture", reader)
    if scenario == "expire":
        client.revoke.assert_not_called()
    else:
        client.revoke.assert_called_once()


def test_duplicate_launcher_reopens_the_shared_window_without_another_login(monkeypatch):
    source = Path(__file__).resolve().parents[1]
    monkeypatch.syspath_prepend(str(source))
    main = runpy.run_path(str(source / "authorize_database_tools.pyw"))["main"]
    signals = Mock(already_open=True)
    activate, run_form = Mock(), Mock()
    monkeypatch.setitem(main.__globals__, "LauncherSignals", lambda **_: signals)
    monkeypatch.setitem(main.__globals__, "run_form", run_form)
    monkeypatch.setitem(main.__globals__, "activate_existing_form", activate)
    main(["--select", "publish"])
    signals.select.assert_called_once_with("publish")
    signals.close.assert_called_once()
    activate.assert_called_once()
    run_form.assert_not_called()


@pytest.mark.skipif(sys.platform != "win32", reason="Windows launcher IPC")
def test_windows_launchers_signal_the_existing_process(monkeypatch):
    source = Path(__file__).resolve().parents[1]
    monkeypatch.syspath_prepend(str(source))
    pytest.importorskip("win32event")
    import win32security
    from proxvox.launcher_signals import LauncherSignals

    instance = "test-" + uuid.uuid4().hex
    monkeypatch.setattr(win32security, "ConvertSidToStringSid", lambda _: instance)
    primary = LauncherSignals()
    try:
        assert not primary.already_open
        result = subprocess.run(
            [sys.executable, "-c",
             "from proxvox.launcher_signals import LauncherSignals\n"
             "import win32security\n"
             f"win32security.ConvertSidToStringSid = lambda _: {instance!r}\n"
             "signals = LauncherSignals()\n"
             "assert signals.already_open\n"
             "signals.select('restore-updater')\n"
             "signals.close()"],
            cwd=source, capture_output=True, text=True,
            creationflags=subprocess.CREATE_NO_WINDOW, timeout=10,
        )
        assert result.returncode == 0, result.stderr
        assert list(primary.selections()) == ["restore-updater"]
        assert list(primary.selections()) == []
    finally:
        primary.close()


def test_a_pending_action_is_named_by_its_digest_and_nothing_else():
    """SS-1656. The id becomes part of a kernel object's name.

    The objects live in this user's own namespace behind a DACL granting only
    this user, so this is not the last line of defence -- but a name assembled
    from an arbitrary string is how a backslash in the wrong place stops being
    theoretical, and an operation id is a digest already.
    """
    from proxvox.launcher_signals import (
        PENDING_PREFIX, pending_action, pending_operation_id,
    )

    good = "a" * 64
    assert pending_action(good) == PENDING_PREFIX + good
    assert pending_operation_id(pending_action(good)) == good
    # Pending operations have their own namespace.
    assert pending_operation_id("restore-updater") is None
    assert pending_operation_id("") is None
    assert pending_operation_id(None) is None

    for bad in ("", None, "short", "A" * 64, "g" * 64, "a" * 63, "a" * 65,
                " " + "a" * 63, "a" * 63 + "\\", "../" + "a" * 61,
                "Local\\\\x", "a" * 32 + "/" + "a" * 31):
        with pytest.raises(ValueError):
            pending_action(bad)
        # And a name built from one is not mistaken for a valid pending action.
        assert pending_operation_id(PENDING_PREFIX + str(bad)) is None


@pytest.mark.skipif(sys.platform != "win32", reason="Windows launcher IPC")
def test_a_separately_approved_operation_can_be_selected_in_the_SHARED_form(monkeypatch):
    """SS-1656, and this is the ticket's actual complaint.

    ACTIONS was a fixed tuple of four, so a separately approved regular-file
    restore -- the FAQ repair -- had no name, could not be selected, and
    needed a DEDICATED authorization form built for it. A second launcher for
    one file.

    RUN ACROSS TWO REAL PROCESSES, like the test above it, because the whole
    point is that the already-open form receives the selection. A single
    process setting and reading its own event would prove nothing about that.
    """
    source = Path(__file__).resolve().parents[1]
    monkeypatch.syspath_prepend(str(source))
    pytest.importorskip("win32event")
    import win32security
    from proxvox.launcher_signals import LauncherSignals, pending_action

    operation = "7" * 64
    name = pending_action(operation)
    instance = "test-" + uuid.uuid4().hex
    monkeypatch.setattr(win32security, "ConvertSidToStringSid", lambda _: instance)
    primary = LauncherSignals(pending=[operation])
    try:
        assert not primary.already_open
        assert primary.actions[:3] == ("publish", "signed-release", "restore-updater")
        assert name in primary.actions

        result = subprocess.run(
            [sys.executable, "-c",
             "from proxvox.launcher_signals import LauncherSignals, pending_action\n"
             "import win32security\n"
             f"win32security.ConvertSidToStringSid = lambda _: {instance!r}\n"
             f"signals = LauncherSignals(pending=[{operation!r}])\n"
             "assert signals.already_open\n"
             f"signals.select(pending_action({operation!r}))\n"
             "signals.close()"],
            cwd=source, capture_output=True, text=True,
            creationflags=subprocess.CREATE_NO_WINDOW, timeout=10,
        )
        assert result.returncode == 0, result.stderr
        # THE OPEN FORM SEES IT. Without this the operator gets a second
        # launcher, which is the defect.
        assert list(primary.selections()) == [name]
        # Auto-reset: drained once and not again.
        assert list(primary.selections()) == []
    finally:
        primary.close()


@pytest.mark.skipif(sys.platform != "win32", reason="Windows launcher IPC")
def test_builtin_actions_still_work_and_an_unknown_action_is_refused(monkeypatch):
    """A form that gained pending operations must not have lost its buttons."""
    source = Path(__file__).resolve().parents[1]
    monkeypatch.syspath_prepend(str(source))
    pytest.importorskip("win32event")
    import win32security
    from proxvox.launcher_signals import ACTIONS, LauncherSignals, pending_action

    instance = "test-" + uuid.uuid4().hex
    monkeypatch.setattr(win32security, "ConvertSidToStringSid", lambda _: instance)
    signals = LauncherSignals(pending=["b" * 64])
    try:
        for action in ACTIONS:
            signals.select(action)
        assert sorted(signals.selections()) == sorted(ACTIONS)

        # An id this instance does not carry is REFUSED, with a message that
        # says what it does carry. It used to be a bare KeyError out of the
        # dict, which is a fine programming slip and a poor diagnostic once an
        # operation can be approved in one process and selected in another.
        with pytest.raises(KeyError) as caught:
            signals.select(pending_action("c" * 64))
        assert "restore-updater" in str(caught.value)
        with pytest.raises(KeyError):
            signals.select("preview")
        with pytest.raises(KeyError):
            signals.select("publish-everything")
    finally:
        signals.close()


@pytest.mark.skipif(sys.platform != "win32", reason="Windows launcher IPC")
def test_a_repeated_pending_id_does_not_become_two_entries(monkeypatch):
    """CreateEvent on an existing name returns a handle to the SAME event.

    So a duplicated id would have given two dict entries pointing at one
    kernel object, and draining either would have drained the other -- a
    selection that vanishes depending on which key was read first.
    """
    source = Path(__file__).resolve().parents[1]
    monkeypatch.syspath_prepend(str(source))
    pytest.importorskip("win32event")
    import win32security
    from proxvox.launcher_signals import ACTIONS, LauncherSignals, pending_action

    instance = "test-" + uuid.uuid4().hex
    monkeypatch.setattr(win32security, "ConvertSidToStringSid", lambda _: instance)
    repeated = "d" * 64
    signals = LauncherSignals(pending=[repeated, repeated, repeated])
    try:
        assert len(signals.actions) == len(ACTIONS) + 1
        assert signals.actions.count(pending_action(repeated)) == 1
        signals.select(pending_action(repeated))
        assert list(signals.selections()) == [pending_action(repeated)]
    finally:
        signals.close()


@pytest.mark.skipif(sys.platform != "win32", reason="Windows launcher IPC")
def test_a_bad_pending_id_builds_no_kernel_objects_at_all(monkeypatch):
    """Validated BEFORE anything is created, not as each one is created.

    A bad id half way down the list would otherwise leave the earlier events
    made and the object half built, and close() is only reached from the
    constructor's own except.
    """
    source = Path(__file__).resolve().parents[1]
    monkeypatch.syspath_prepend(str(source))
    pytest.importorskip("win32event")
    import win32event
    import win32security
    from proxvox.launcher_signals import LauncherSignals

    instance = "test-" + uuid.uuid4().hex
    monkeypatch.setattr(win32security, "ConvertSidToStringSid", lambda _: instance)
    created = []
    real = win32event.CreateEvent
    monkeypatch.setattr(win32event, "CreateEvent",
                        lambda *a: (created.append(a[-1]), real(*a))[1])
    with pytest.raises(ValueError):
        LauncherSignals(pending=["e" * 64, "not-a-digest"])
    assert created == [], created


# ===== SNAPSMACK EOF =====
