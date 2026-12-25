"""No SUYB test may reach the owner's real batch-job folder (SS-2138).

conftest.py gives every test its own empty SUYB_BATCH_JOBS_DIR. These checks
fail if that fixture is removed, renamed away, or stops reaching batch_job.py,
before any test gets the chance to open a dialog over, or quarantine, the
owner's interrupted backup records. Nothing here opens the real folder; it
only compares paths.

# SNAPSMACK_EOF_HEADER
# Last non-empty line must be the Python SNAPSMACK EOF marker.
"""

import os

import batch_job
from conftest import REAL_BATCH_JOBS_DIR


def _norm(path):
    return os.path.normcase(os.path.abspath(path))


def test_every_test_gets_its_own_batch_jobs_folder(tmp_path):
    jobs = batch_job.default_jobs_dir()
    assert _norm(jobs) == _norm(tmp_path / "suyb_batch_jobs")
    real = _norm(REAL_BATCH_JOBS_DIR)
    assert _norm(jobs) != real
    assert not _norm(jobs).startswith(real + os.sep)


def test_without_the_fixture_the_real_folder_is_what_would_be_used(monkeypatch):
    # Proves the guard above guards something: take the variable away and
    # batch_job.py falls back to the real folder. Only the path is compared.
    monkeypatch.delenv("SUYB_BATCH_JOBS_DIR", raising=False)
    assert _norm(batch_job.default_jobs_dir()) == _norm(REAL_BATCH_JOBS_DIR)

# ===== SNAPSMACK EOF =====
