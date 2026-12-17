"""The install bundle: can the host actually be moved off the broken writer?

The stable-session writer fixes a window that dies at the first ticket
renewal. None of that reaches Sean unless the launcher and the provisioning
script will install it over what is ALREADY on his host, and Codex found in
room 9457 that they would not.

Two files pin the same writer hash and one of them builds a URL from a commit.
A hash typed into two places drifts, and a commit typed by hand 404s on the
host rather than on the machine that typed it -- I invented a full SHA from a
short one while writing this and caught it only by asking git. So the drift is
asserted here rather than trusted.

# SNAPSMACK_EOF_HEADER
# Last non-empty line must be the Python SNAPSMACK EOF marker.
"""

import hashlib
import importlib.util
import os
import pathlib
import re
import shutil
import tempfile
import unittest


ROOT = os.path.abspath(os.path.join(os.path.dirname(__file__), ".."))
LAUNCHER = os.path.join(ROOT, "authorize_database_tools.pyw")
PROVISION = os.path.join(ROOT, "server", "provision-host-writer.sh")
WRITER = os.path.join(ROOT, "server", "proxvox_writer.py")


def _text(path):
    with open(path, encoding="utf-8") as stream:
        return stream.read()


def _launcher():
    """Import the .pyw by path. It is a script, not an importable module."""
    spec = importlib.util.spec_from_loader(
        "proxvox_launcher_under_test",
        importlib.machinery.SourceFileLoader(
            "proxvox_launcher_under_test", LAUNCHER),
    )
    module = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(module)
    return module


def _sh_value(key):
    match = re.search(r"^%s=(\S+)" % re.escape(key), _text(PROVISION), re.M)
    return match.group(1) if match else None


class PinAgreementTests(unittest.TestCase):
    """The same writer, named in two files, must be the SAME writer."""

    def test_the_launcher_and_the_provisioner_pin_the_same_writer(self):
        module = _launcher()
        self.assertEqual(module.EXECUTOR_WRITER, _sh_value("WRITER_SHA256"),
                         "the launcher and provision-host-writer.sh have drifted")

    def test_the_launcher_and_provisioner_accept_the_same_predecessors(self):
        module = _launcher()
        predecessor_case = _text(PROVISION).split('case "$prior" in', 1)[1].split("esac", 1)[0]
        shell_pins = set(re.findall(r"\b[0-9a-f]{64}\b", predecessor_case))
        self.assertEqual(set(module.UPGRADABLE_WRITERS), shell_pins)

    def test_the_pinned_hash_IS_the_writer_in_this_tree(self):
        """Not just equal to each other. Equal to the actual file.

        Both could agree on a hash that is nobody's writer, which is what
        happens when a pin is copied from a room message rather than measured.
        """
        with open(WRITER, "rb") as stream:
            raw = stream.read()
        # The pin is against the COMMITTED bytes, so compare on LF. A Windows
        # checkout can hold CRLF and hash differently -- that difference is
        # the whole reason this is checked against normalised bytes and the
        # URL fetch is checked separately where the real bytes are served.
        measured = hashlib.sha256(raw.replace(b"\r\n", b"\n")).hexdigest()
        self.assertEqual(_sh_value("WRITER_SHA256"), measured)

    def test_the_pinned_commit_is_a_full_sha_and_not_a_short_one(self):
        """A short SHA in a raw.githubusercontent URL does not resolve.

        And a full one typed by hand from a short one is a guess. I made
        exactly that mistake writing this bundle: 0f619021 became forty
        invented characters that would have 404ed on Sean's host.
        """
        commit = _sh_value("WRITER_COMMIT")
        self.assertIsNotNone(commit)
        self.assertEqual(len(commit), 40, commit)
        self.assertTrue(re.fullmatch(r"[0-9a-f]{40}", commit), commit)

    def test_the_url_is_built_from_the_pinned_commit(self):
        source = _text(PROVISION)
        self.assertIn("${WRITER_COMMIT}/tools/proxvox/server/proxvox_writer.py",
                      source)
        # No branch name anywhere in the fetch URL. A branch moves.
        self.assertNotIn("/refs/heads/", source)
        for moving in ("/dev/tools/proxvox", "/main/tools/proxvox"):
            self.assertNotIn(moving, source)


class PrepareIsExecutedTests(unittest.TestCase):
    """prepare() is RUN here, and a mutant is why this class exists.

    Every other assertion in this file reads a constant or a line of source.
    A mutant that replaced `if live not in accepted:` with `if False:` --
    deleting the refusal of an unreviewed writer outright -- SURVIVED all of
    them, because nothing executed the function. That is the habit I have been
    warned about: checking that a guard is written rather than that it works.

    The package is substituted for one temporary file whose digest is
    measured, not invented. prepare() hashes what is on disk before it looks
    at the host at all, so there is no faking the reviewed bytes -- and the
    logic under test is the comparison, not the identity of the artifacts.
    """

    def setUp(self):
        self.module = _launcher()
        self.tmp = tempfile.mkdtemp(prefix="proxvox-stage-")
        self.addCleanup(shutil.rmtree, self.tmp, True)
        body = b"#!/usr/bin/python3\n# staged writer for the test\n"
        with open(os.path.join(self.tmp, "w.py"), "wb") as stream:
            stream.write(body)
        self.wanted = hashlib.sha256(body).hexdigest()
        self.module.ROOT = pathlib.Path(self.tmp)
        self.module.PACKAGE = (
            ("w.py", "proxvox-writer", self.wanted,
             self.module.UPGRADABLE_WRITERS),
        )

    def _prepare(self, live):
        class Reader:
            def read_file(self, path):
                return {"sha256": live}
        return self.module.prepare(Reader())

    def test_a_five_hour_host_yields_a_pending_write(self):
        """CT101. The install has to happen, not be refused."""
        pending = self._prepare(self.module.FIVE_HOUR_WRITER)
        self.assertEqual(len(pending), 1)
        path, wanted, live, data = pending[0]
        self.assertTrue(path.endswith("proxvox-writer"), path)
        self.assertEqual(wanted, self.wanted)
        self.assertEqual(live, self.module.FIVE_HOUR_WRITER)
        self.assertEqual(hashlib.sha256(data).hexdigest(), self.wanted)

    def test_every_reviewed_predecessor_yields_a_pending_write(self):
        for live in self.module.UPGRADABLE_WRITERS:
            self.assertEqual(len(self._prepare(live)), 1, live)

    def test_an_UNREVIEWED_writer_is_REFUSED_and_nothing_is_pending(self):
        """The mutant that survived. Executed now, not asserted about."""
        with self.assertRaises(RuntimeError) as caught:
            self._prepare("9" * 64)
        message = str(caught.exception)
        # It says what is installed and what would be accepted, because a
        # refusal nobody can act on sends the operator to the source.
        self.assertIn("9" * 64, message)
        self.assertIn(self.module.FIVE_HOUR_WRITER, message)
        self.assertIn(self.wanted, message)

    def test_a_host_ALREADY_at_the_wanted_hash_has_nothing_pending(self):
        """Idempotent. Re-running the install must not rewrite the file."""
        self.assertEqual(self._prepare(self.wanted), [])

    def test_a_missing_file_on_the_host_is_refused_not_installed_blindly(self):
        """current_hash returns "-" for an absent file.

        "-" is in the accepted set for the two dependency files, which are
        genuinely new, and is NOT for the writer -- a host with no writer at
        all is not a host this upgrade path understands.
        """
        with self.assertRaises(RuntimeError):
            self._prepare("-")

    def test_a_staged_file_that_does_not_match_its_pin_is_refused_FIRST(self):
        """Before the host is consulted at all.

        If the staged bytes are wrong, what the host has is irrelevant -- and
        asking the host first would mean a network round trip to decide
        something already decided locally.
        """
        with open(os.path.join(self.tmp, "w.py"), "ab") as stream:
            stream.write(b"# tampered\n")
        asked = []

        class Reader:
            def read_file(self, path):
                asked.append(path)
                return {"sha256": self.wanted if False else "-"}

        with self.assertRaises(RuntimeError) as caught:
            self.module.prepare(Reader())
        self.assertIn("staged package", str(caught.exception))
        self.assertEqual(asked, [], "the host was consulted before the local check")


class DeadlockTests(unittest.TestCase):
    """The form must still be able to START. I broke this with the pin.

    Both callers of prepare() refused to authorize while ANYTHING was
    pending. That was right while a pending item was a file the old writer
    could not install. It stopped being right the moment the wanted writer
    became the stable-session one, because then the pending item IS the
    upgrade -- and installing it needs an authorized session, which the
    refusal prevents. Authorize blocked on the install, the install blocked on
    authorize, and the form would not have started on CT101.

    Codex's compatibility pass on 673c8aeb could not have caught it. He
    exercised prepare() and fleet_sites() directly; this is about what
    check_host() and authorize() DO with prepare()'s answer.
    """

    def setUp(self):
        self.module = _launcher()
        self.writer_path = self.module.HOST_PATH + "proxvox-writer"

    def _item(self, live, path=None):
        return (path or self.writer_path, self.module.EXECUTOR_WRITER,
                live, b"bytes")

    def test_a_pending_writer_upgrade_does_NOT_block_authorization(self):
        """The whole point. Every reviewed predecessor is session work."""
        for live in self.module.UPGRADABLE_WRITERS:
            upgradable, blocking = self.module.upgrades_in_session(
                [self._item(live)])
            self.assertEqual(len(upgradable), 1, live)
            self.assertEqual(blocking, [], live)

    def test_a_pending_DEPENDENCY_still_blocks(self):
        """A file the old writer cannot place is a genuine stop.

        The operator must not be asked for a code that cannot be used, so
        this half of the old behaviour is deliberately kept.
        """
        other = self.module.HOST_PATH + "proxvox_database.py"
        upgradable, blocking = self.module.upgrades_in_session(
            [self._item("-", path=other)])
        self.assertEqual(upgradable, [])
        self.assertEqual(len(blocking), 1)

    def test_an_UNREVIEWED_live_writer_blocks_rather_than_being_upgraded(self):
        """prepare() would already have raised on this, so it is belt and
        braces -- but upgrades_in_session must not be the place where an
        unreviewed hash becomes acceptable."""
        upgradable, blocking = self.module.upgrades_in_session(
            [self._item("9" * 64)])
        self.assertEqual(upgradable, [])
        self.assertEqual(len(blocking), 1)

    def test_nothing_pending_means_nothing_to_do_and_nothing_to_block(self):
        self.assertEqual(self.module.upgrades_in_session([]), ([], []))

    def test_report_preflight_EMITS_the_refusal_and_returns_None(self):
        """The guard, executed. Two mutants survived until it lived here.

        With only preflight() extracted, `if refusal:` still sat in each
        caller, and replacing either with `if False:` left every test green --
        check_host() is nested inside a tkinter function and cannot be run at
        all. A guard in unreachable code is a guard nobody can hold.
        """
        module = self.module
        other = module.HOST_PATH + "proxvox_database.py"
        module.prepare = lambda reader: [self._item("-", path=other)]
        said = []
        self.assertIsNone(module.report_preflight(object(), said.append))
        self.assertEqual(len(said), 1)
        self.assertIn(other, said[0])

    def test_the_switchover_notice_says_it_happens_ONCE_EVER(self):
        """The PM's ruling in room 9468 is the spec for this string.

        Two prompts are accepted for the one-time switchover only, and "the
        notice has to say plainly that this extra prompt happens once, ever."
        My first version said what to click and not that it was a one-off,
        which reads like the new normal -- the impression that would make a
        24-hour window feel like a worse deal than the five hours it replaces.

        It is asserted here because the notice used to be built inside
        check_host(), nested in a tkinter function, so the one sentence the
        ruling is about was the one sentence nothing could check.
        """
        module = self.module
        module.prepare = lambda reader: [self._item(module.FIVE_HOUR_WRITER)]
        said = []
        upgradable = module.report_preflight(object(), said.append)
        self.assertEqual(len(upgradable), 1)
        self.assertEqual(said, [module.SWITCHOVER_NOTICE])

        notice = module.SWITCHOVER_NOTICE
        # The ruling's requirement, in the operator's words rather than ours.
        self.assertIn("ONCE, EVER", notice)
        self.assertIn("two codes", notice)
        self.assertIn("not see this message again", notice)
        # And it still says what to DO, which is the half it already had.
        self.assertIn("Enable 24-hour sessions", notice)
        self.assertIn("24-hour window", notice)

    def test_an_already_switched_host_is_told_nothing(self):
        """The notice is for the one-time switchover and no other time.

        A host already on the stable-session writer has nothing pending, so
        it must not be shown a message about a changeover that is behind it.
        """
        module = self.module
        module.prepare = lambda reader: []
        said = []
        self.assertEqual(module.report_preflight(object(), said.append), [])
        self.assertEqual(said, [])

    def test_an_up_to_date_host_is_NOT_mistaken_for_a_refusal(self):
        """None rather than False, and this is why.

        An empty list is a real answer -- nothing pending, carry on. A caller
        testing `if not upgradable` would have stopped a host that was already
        up to date, which is the most common case once the rollout is done.
        """
        module = self.module
        module.prepare = lambda reader: []
        said = []
        result = module.report_preflight(object(), said.append)
        self.assertEqual(result, [])
        self.assertIsNotNone(result)
        self.assertEqual(said, [])

    def test_authorize_REFUSES_WITHOUT_TOUCHING_CREDENTIALS(self):
        """authorize() is module level, so the real thing is run here.

        What matters is not only that it publishes the refusal but that it
        gets nowhere near the password: no WriteClient is constructed, so
        nothing is sent to Proxmox and no code is spent.
        """
        module = self.module
        other = module.HOST_PATH + "proxvox-pymysql.whl"
        module.prepare = lambda reader: [self._item("-", path=other)]
        module.AuditBuffer = lambda path: object()
        module.RootReadBroker = lambda host, user, audit: object()
        module.ScopedFileWriter = lambda host, audit, key: object()
        built = []
        module.WriteClient = lambda *a, **k: built.append(a) or object()
        said, retained = [], []

        module.authorize("root@pam", "a-password", "012345",
                         said.append, lambda *a: retained.append(a))

        self.assertEqual(len(said), 1, said)
        self.assertIn(other, said[0])
        self.assertEqual(built, [], "a write client was built despite the refusal")
        self.assertEqual(retained, [], "a session was retained despite the refusal")

    def test_preflight_RETURNS_A_SENTENCE_when_something_really_blocks(self):
        """Two mutants survived until this existed.

        `if blocking:` became `if False:` in check_host() and again in
        authorize(), and every test stayed green -- they asserted the splitter
        was CALLED and never that its answer was acted on. check_host() is
        nested inside a tkinter function and cannot be executed at all, so the
        decision moved out here where it can be.
        """
        module = self.module
        other = module.HOST_PATH + "proxvox_database.py"
        module.prepare = lambda reader: [self._item("-", path=other)]
        upgradable, refusal = module.preflight(object())
        self.assertEqual(upgradable, [])
        self.assertIsNotNone(refusal)
        # A sentence an operator standing at a dialog can act on, naming the
        # file. A bare True would not tell them what to do.
        self.assertIn(other, refusal)
        self.assertIn("cannot install", refusal)

    def test_preflight_returns_NO_refusal_for_a_writer_upgrade(self):
        """The deadlock case. The session is what installs it."""
        module = self.module
        module.prepare = lambda reader: [self._item(module.FIVE_HOUR_WRITER)]
        upgradable, refusal = module.preflight(object())
        self.assertEqual(len(upgradable), 1)
        self.assertIsNone(refusal)

    def test_preflight_on_a_host_with_nothing_pending(self):
        module = self.module
        module.prepare = lambda reader: []
        self.assertEqual(module.preflight(object()), ([], None))

    def test_a_blocking_item_beside_an_upgrade_still_refuses(self):
        """Both at once: the refusal wins, and the upgrade is still reported.

        A form that saw one upgradable item and stopped looking would ask for
        a code it cannot use.
        """
        module = self.module
        other = module.HOST_PATH + "proxvox-pymysql.whl"
        module.prepare = lambda reader: [
            self._item(module.FIVE_HOUR_WRITER),
            self._item("-", path=other),
        ]
        upgradable, refusal = module.preflight(object())
        self.assertEqual(len(upgradable), 1)
        self.assertIsNotNone(refusal)
        self.assertIn(other, refusal)

    def test_both_callers_went_through_it_and_neither_blocks_on_everything(self):
        """SOURCE assertions, labelled as such, and they earn their place.

        The behaviour above is in a pure function the tests can run. What they
        cannot run is tkinter's check_host() or authorize()'s full preflight.
        So this pins that neither of them still refuses on a bare truthy
        prepare() -- which is the exact line that caused the deadlock, and
        would cause it again if either caller were reverted while
        upgrades_in_session stayed.
        """
        source = _text(LAUNCHER)
        stripped = re.sub(r"#[^\n]*", "", source)
        self.assertNotIn("if prepare(reader):", stripped)
        self.assertNotIn("pending = prepare(reader)\n            if pending:",
                         stripped)
        # Both callers consult the splitter.
        # THE CALL SITES, not every mention. Counting "preflight(reader)"
        # matched the function's own def line and gave 3 -- a needle that
        # matches its own definition, which is the same mistake as a needle
        # that matches its own comment.
        # THE TWO CALL LINES, named exactly. Counting a function NAME
        # matches its own def -- I got 3 != 2 three separate times today
        # doing exactly that, with three different names. A count of a
        # bare identifier is not a check, it is a coincidence waiting.
        self.assertEqual(
            stripped.count("if report_preflight(reader, publish) is None:"), 1)
        self.assertEqual(
            stripped.count("if report_preflight(reader, notes.append) is None:"), 1)
        # A CHECK FOR THE OLD MESSAGE TEXT USED TO SIT HERE AND IT MATCHED ITS
        # OWN EXPLANATION. upgrades_in_session's docstring QUOTES the old
        # refusal while describing why it is gone, and stripping `#` comments
        # does not strip a docstring, so the assertion failed on the very
        # prose that documents the fix. It is removed rather than patched:
        # the two assertions above pin the behaviour by its code, and a third
        # one phrased as prose only added a way to be wrong about it.
        # (Same class of mistake as several others today -- a needle that
        # matches the commentary instead of the thing.)


class UpgradePathTests(unittest.TestCase):
    """prepare() has to upgrade the host that actually exists. (room 9457)"""

    def setUp(self):
        self.module = _launcher()

    def test_a_five_hour_host_is_UPGRADED_and_not_refused(self):
        """The only install that matters, and it used to be refused.

        prepare() compared the live hash against exactly two values. CT101 is
        on the five-hour ticket-keyed writer, which was the `wanted` value of
        the old pin and is not the `wanted` value now -- so with a
        single-predecessor pin it raised "the installed host files differ from
        the reviewed pins" and the install stopped on the one machine it was
        for.
        """
        module = self.module
        self.assertIn(module.FIVE_HOUR_WRITER, module.UPGRADABLE_WRITERS)
        self.assertNotEqual(module.STABLE_SESSION_WRITER, module.FIVE_HOUR_WRITER)

    def test_every_reviewed_predecessor_is_upgradable(self):
        module = self.module
        for name in ("OLD_WRITER", "FIVE_HOUR_WRITER", "FLEET_WRITER"):
            self.assertIn(getattr(module, name), module.UPGRADABLE_WRITERS, name)

    def test_the_accepted_set_is_NOT_a_wildcard(self):
        """"Upgrade from whatever is there" would install over a file nobody
        has reviewed, which is the opposite of what a pin is for."""
        module = self.module
        self.assertEqual(set(module.UPGRADABLE_WRITERS), {
            module.OLD_WRITER, module.FIVE_HOUR_WRITER,
            module.FLEET_WRITER, module.PRE_TRANSACTION_WRITER,
            # SS-1615: the stable-session writer is the one installed now,
            # so it becomes a reviewed predecessor of the executor writer.
            module.STABLE_SESSION_WRITER,
        })
        unknown = "9" * 64
        self.assertNotIn(unknown, module.UPGRADABLE_WRITERS)
        for entry in module.UPGRADABLE_WRITERS:
            self.assertTrue(re.fullmatch(r"[0-9a-f]{64}", entry), entry)

    def test_the_writer_entry_carries_a_TUPLE_of_predecessors(self):
        """A mutant that put the single value back would otherwise pass.

        PACKAGE's fourth field used to be one hash. If it reverts to a bare
        string, `live not in accepted` becomes a SUBSTRING test rather than a
        membership test -- which would accept any hash containing the accepted
        one and reject the accepted one's equals. Worse than the bug it
        replaced, and silent.
        """
        module = self.module
        for local, remote, wanted, accepted in module.PACKAGE:
            self.assertIsInstance(accepted, tuple, remote)
            self.assertTrue(re.fullmatch(r"[0-9a-f]{64}", wanted), remote)

    def test_the_fleet_path_no_longer_demands_the_fleet_writer_by_hash(self):
        """The regression I almost shipped, pinned so it cannot come back.

        fleet_sites() used to refuse unless the installed file hashed to
        FLEET_WRITER. Once the stable-session writer is installed the live
        hash is neither five-hour nor fleet, so the swap is skipped and that
        check raises -- the fleet update path would have broken the moment the
        window was fixed, on Sean's host, right after an install he approved.

        The merged writer provides the fleet scope itself, so the scope check
        is the real test and the file-hash check asked the wrong question.
        """
        source = _text(LAUNCHER)
        body = source[source.index("def fleet_sites("):]
        body = body[:body.index("\ndef ")]
        self.assertNotIn(
            'if current_hash(reader, path) != FLEET_WRITER:\n'
            '        raise RuntimeError("The host could not verify its fleet',
            body)
        # The scope check is still there, and it is the load-bearing one.
        self.assertIn('writer.scope().get("signed_release"', body)
        self.assertIn("len(sites) != 23", body)

    def test_the_merged_writer_really_does_serve_the_fleet_scope(self):
        """Measured in the writer, because the point above rests on it.

        If proxvox_writer.py did not declare the sites and the release, then
        dropping the hash check would have swapped a loud failure for a quiet
        one.
        """
        writer = _text(WRITER)
        self.assertIn('"signed_release": {"version": FLEET_RELEASE', writer)
        sites = re.search(r"FLEET_SITES\s*=\s*\((.*?)\n\)", writer, re.S)
        self.assertIsNotNone(sites)
        self.assertEqual(len(re.findall(r'"[^"]+"', sites.group(1))), 23)
        release = re.search(r'FLEET_RELEASE\s*=\s*"([^"]+)"', writer)
        self.assertEqual(release.group(1), "0.7.1012D")
        # And the launcher demands that same version, so the two agree.
        from proxvox.fleet_release import VERSION
        self.assertEqual(VERSION, release.group(1))


if __name__ == "__main__":                                      # pragma: no cover
    unittest.main()

# ===== SNAPSMACK EOF =====
