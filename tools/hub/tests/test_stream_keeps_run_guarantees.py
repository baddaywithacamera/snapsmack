"""subprocess_limits.stream() gives the same two guarantees run() gives.

stream() came in on the Generative Fill branch (the progress bar and the stop
button). It was written before dev added two things to run(): no console
window for a worker (Sean: console windows popping up and stealing focus) and
the SS-1350 DEV LOG start/exit trace. When the branch was integrated, stream()
was given both, because a Generative Fill is exactly the long child that most
needs them. These tests hold that.
"""

# SNAPSMACK_EOF_HEADER
#     # ===== SNAPSMACK EOF =====
# Last non-empty line of this file MUST match the line above.
# Missing or different = truncated/corrupted. Restore before saving.

import io
import os
import subprocess
import unittest
from unittest.mock import patch

import subprocess_limits


class _FakeProcess:
    def __init__(self, returncode=0, out="step 1\nstep 2\n"):
        self.pid = 4242
        self.returncode = returncode
        self.stdout = io.StringIO(out)
        self.stderr = io.StringIO("")
        self._handle = 0
        self.killed = False

    def poll(self):
        return self.returncode

    def kill(self):
        self.killed = True

    def wait(self):
        return self.returncode


class StreamGuaranteeTests(unittest.TestCase):
    def _run(self, **kwargs):
        seen, traced = {}, []

        def fake_popen(args, **kw):
            seen.update(kw)
            return _FakeProcess()
        with patch.object(subprocess_limits.subprocess, "Popen", fake_popen), \
                patch.object(subprocess_limits, "_assign_windows_job", lambda p, m: (None, None)), \
                patch.object(subprocess_limits, "_trace", lambda ev, **f: traced.append((ev, f))):
            result = subprocess_limits.stream([os.path.join("x", "python.exe"), "runner.py", "--secret-path"],
                                              timeout=5, memory_bytes=1, **kwargs)
        return seen, traced, result

    def test_no_console_window_by_default(self):
        seen, _, result = self._run()
        if os.name == "nt":
            self.assertEqual(seen.get("creationflags"), getattr(subprocess, "CREATE_NO_WINDOW", 0))
        self.assertEqual(result.stdout, "step 1\nstep 2\n")

    def test_a_caller_that_wants_a_console_keeps_its_own_flags(self):
        seen, _, _ = self._run(creationflags=0x10)
        self.assertEqual(seen.get("creationflags"), 0x10)

    def test_dev_log_traces_start_and_exit_with_argv0_only(self):
        _, traced, _ = self._run()
        events = [ev for ev, _ in traced]
        self.assertEqual(events, ["child.start", "child.exit"])
        start, exit_ = traced[0][1], traced[1][1]
        self.assertEqual(start["exe"], "python.exe")
        self.assertEqual(exit_["code"], 0)
        self.assertNotIn("--secret-path", repr(traced), "the rest of the command line is never logged")

    def test_a_stopped_fill_is_traced_as_cancelled(self):
        traced = []

        class Running(_FakeProcess):
            def poll(self):
                return None if not self.killed else -9
        with patch.object(subprocess_limits.subprocess, "Popen", lambda a, **k: Running()), \
                patch.object(subprocess_limits, "_assign_windows_job", lambda p, m: (None, None)), \
                patch.object(subprocess_limits, "_trace", lambda ev, **f: traced.append((ev, f))):
            with self.assertRaises(subprocess_limits.Cancelled):
                subprocess_limits.stream(["python.exe"], timeout=5, memory_bytes=1,
                                         should_cancel=lambda: True, poll_seconds=0)
        self.assertEqual([ev for ev, _ in traced], ["child.start", "child.exit"])
        self.assertEqual(traced[1][1]["code"], "cancelled")


if __name__ == "__main__":
    unittest.main()

# ===== SNAPSMACK EOF =====
