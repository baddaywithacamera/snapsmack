"""Run the database transaction and restore against a disposable MariaDB server.

# SNAPSMACK_EOF_HEADER
# Last non-empty line must be the canonical SNAPSMACK EOF marker.
"""

from contextlib import closing
from datetime import datetime
import hashlib
import json
import os
from pathlib import Path
import secrets
import socket
import subprocess
import sys
import time

import pytest

sys.path.insert(0, str(Path(__file__).resolve().parents[1] / "server"))
from proxvox_database import (

    DatabaseBatch, RowUpdate, UnsafeDatabaseUpdate, apply_row_update, connect_site_database,
    read_row_fingerprint, run_database_batch,
)


@pytest.fixture
def database(tmp_path):
    bindir = os.environ.get("PROXVOX_TEST_MARIADB_BIN")
    if not bindir or os.name != "nt":
        pytest.skip("No disposable MariaDB Windows distribution configured")
    pymysql = pytest.importorskip("pymysql")
    binaries = Path(bindir)
    with socket.socket() as available:
        available.bind(("127.0.0.1", 0))
        port = available.getsockname()[1]
    password = secrets.token_urlsafe(30)
    data = tmp_path / "data"
    flags = subprocess.CREATE_NO_WINDOW
    initialized = subprocess.run(
        [str(binaries / "mariadb-install-db.exe"), f"--datadir={data}",
         f"--password={password}", f"--port={port}", "--silent"],
        capture_output=True, creationflags=flags, timeout=45,
    )
    assert initialized.returncode == 0, "fixture initialization failed"
    server = subprocess.Popen(
        [str(binaries / "mariadbd.exe"), f'--defaults-file={data / "my.ini"}',
         "--bind-address=127.0.0.1", f"--port={port}"],
        stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL, creationflags=flags,
    )
    try:
        deadline = time.monotonic() + 20
        while True:
            try:
                connection = pymysql.connect(
                    host="127.0.0.1", port=port, user="root", password=password,
                    connect_timeout=1, charset="utf8mb4", binary_prefix=True,
                )
                break
            except pymysql.MySQLError:
                if server.poll() is not None or time.monotonic() > deadline:
                    pytest.fail("fixture MariaDB exited or timed out")
                time.sleep(0.25)

        with closing(connection):
            with connection.cursor() as cursor:
                cursor.execute("CREATE DATABASE fixture CHARACTER SET utf8mb4")
                cursor.execute(
                    "CREATE TABLE fixture.pages (id INT PRIMARY KEY, content TEXT, raw_data BLOB) ENGINE=InnoDB")
                cursor.executemany(
                    "INSERT INTO fixture.pages VALUES (%s,%s,%s)",
                    [(4, "before 'quoted'", b"\x00\xff"), (5, "other row", b"xyz")],
                )
            connection.commit()
            yield connection, port, password
    finally:
        server.terminate()
        server.wait(timeout=15)


def test_backed_up_batch_rolls_back_and_preserves_generated_insert_references(database, tmp_path):
    connection, _, _ = database
    pymysql = pytest.importorskip("pymysql")
    backup = tmp_path / "table-backup"
    backup.mkdir(mode=0o700)
    with connection.cursor() as cursor:
        cursor.execute(
            "ALTER TABLE fixture.pages ADD updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP "
            "ON UPDATE CURRENT_TIMESTAMP"
        )
        cursor.execute("UPDATE fixture.pages SET updated_at='2001-01-01 00:00:00'")
        cursor.execute(
            "CREATE TABLE fixture.mosaics (id INT PRIMARY KEY AUTO_INCREMENT, "
            "title VARCHAR(80) NOT NULL UNIQUE) ENGINE=InnoDB"
        )
        cursor.execute("INSERT INTO fixture.mosaics (title) VALUES ('existing')")
    connection.commit()
    changes = [
        {"operation": "insert", "table": "mosaics", "values": {"title": "new"}, "save_id": "mosaic"},
        {"operation": "update", "table": "pages", "key": 4,
         "values": {"content": {"insert_id": "mosaic", "before": "[mosaic:", "after": "]"}}},
    ]
    invalid = DatabaseBatch("fixture", changes + [
        {"operation": "insert", "table": "mosaics", "values": {"title": "existing"}},
    ])
    audits = []

    def record(detail):
        assert hashlib.sha256(Path(detail["backup_path"]).read_bytes()).hexdigest() == detail["backup_sha256"]
        audits.append(detail)

    with pytest.raises(pymysql.IntegrityError) as failed:
        run_database_batch(connection, invalid, run_database_batch(connection, invalid)["expected"],
                           backup, attest=lambda: None, record_intent=record)
    assert failed.value.args[0] == 1062
    with connection.cursor() as cursor:
        cursor.execute("SELECT content, CAST(updated_at AS CHAR) FROM fixture.pages WHERE id=4")
        assert cursor.fetchone() == ("before 'quoted'", "2001-01-01 00:00:00")
        cursor.execute("SELECT title FROM fixture.mosaics")
        assert cursor.fetchall() == (("existing",),)
    connection.rollback()
    batch = DatabaseBatch("fixture", changes)
    preview = run_database_batch(connection, batch)
    assert preview["tables"] == ["mosaics", "pages"]
    with pytest.raises(UnsafeDatabaseUpdate, match="changed since preview"):
        run_database_batch(connection, batch, "0" * 64, backup,
                           attest=lambda: None, record_intent=record)
    result = run_database_batch(connection, batch, preview["expected"], backup,
                                attest=lambda: None, record_intent=record)
    assert result["verified"] and len(audits) == 2
    saved = json.loads(Path(result["backup_path"]).read_bytes())
    with connection.cursor() as cursor:
        cursor.execute("SELECT content, CAST(updated_at AS CHAR) FROM fixture.pages WHERE id=4")
        content, timestamp = cursor.fetchone()
        assert content == f"[mosaic:{result['insert_ids']['mosaic']}]"
        assert timestamp > "2001-01-01 00:00:00"
        # Prove the saved DDL and rows are executable and restore the timestamp and binary value.
        cursor.execute("USE fixture")
        for name, data in saved["tables"].items():
            cursor.execute(f"RENAME TABLE `{name}` TO `{name}_modified`")
            cursor.execute(data["schema"])
            for statement in data["snapshot_inserts"]:
                cursor.execute(statement)
        cursor.execute("SELECT content,raw_data,CAST(updated_at AS CHAR) FROM fixture.pages WHERE id=4")
        assert cursor.fetchone() == ("before 'quoted'", b"\x00\xff", "2001-01-01 00:00:00")
        cursor.execute("SELECT title FROM fixture.mosaics")
        assert cursor.fetchall() == (("existing",),)


def test_batch_datetime_readback_preserves_precision_and_rolls_back_on_loss(database, tmp_path):
    connection, _, _ = database
    with connection.cursor() as cursor:
        cursor.execute("CREATE TABLE fixture.times (id INT PRIMARY KEY, published DATETIME(3) NULL) ENGINE=InnoDB")
    connection.commit()

    def insert(id_, timestamp):
        return {"operation": "insert", "table": "times", "values": {"id": id_, "published": timestamp}}

    def apply(changes):
        batch = DatabaseBatch("fixture", changes)
        preview = run_database_batch(connection, batch)
        return run_database_batch(connection, batch, preview["expected"], tmp_path,
                                  attest=lambda: None, record_intent=lambda _: None)

    assert apply([insert(1, "2026-12-07 19:48:25.123"), insert(2, None)])["verified"]
    with pytest.raises(UnsafeDatabaseUpdate, match="did not match its readback"):
        apply([insert(3, "2026-12-07 19:48:25"), insert(4, "2026-12-07 19:48:25.123456")])
    with connection.cursor() as cursor:
        cursor.execute("SELECT id, published FROM fixture.times ORDER BY id")
        assert cursor.fetchall() == ((1, datetime(2026, 12, 7, 19, 48, 25, 123000)), (2, None))


def test_locked_row_backup_audit_rollback_and_restore(database, tmp_path):
    database, _, _ = database
    backup = tmp_path / "backup"
    backup.mkdir(mode=0o700)
    change = RowUpdate("fixture", "pages", "id", 4, "content", "updated 'é' 🌑")
    before = read_row_fingerprint(database, change)
    callbacks = []

    def unavailable(_detail):
        raise RuntimeError("fixture audit unavailable")

    with pytest.raises(RuntimeError, match="fixture audit unavailable"):
        apply_row_update(database, change, before, backup, attest=lambda: None, record_intent=unavailable)
    assert read_row_fingerprint(database, change) == before

    def record(detail):
        path = Path(detail["backup_path"])
        assert path.is_file() and hashlib.sha256(path.read_bytes()).hexdigest() == detail["backup_sha256"]
        assert change.value not in repr(detail)
        callbacks.append("audit")

    def revoke_before_commit():
        callbacks.append("attested")
        if callbacks.count("attested") == 2:
            raise RuntimeError("authorization revoked")

    with pytest.raises(RuntimeError, match="authorization revoked"):
        apply_row_update(database, change, before, backup,
                         attest=revoke_before_commit, record_intent=record)
    assert read_row_fingerprint(database, change) == before
    callbacks.clear()

    result = apply_row_update(database, change, before, backup,
                              attest=lambda: callbacks.append("attested"), record_intent=record)
    assert callbacks == ["audit", "attested", "attested"]
    assert read_row_fingerprint(database, change) == result["after_sha256"] != before

    with pytest.raises(UnsafeDatabaseUpdate, match="changed since preview"):
        apply_row_update(database, change, before, backup, attest=lambda: None, record_intent=record)

    stored = json.loads(Path(result["backup_path"]).read_bytes())
    with database.cursor() as cursor:
        cursor.execute(stored["restore_update"])
        cursor.execute("SELECT * FROM fixture.pages ORDER BY id")
        assert cursor.fetchall() == ((4, "before 'quoted'", b"\x00\xff"), (5, "other row", b"xyz"))
    database.commit()
    assert read_row_fingerprint(database, change) == before

    with database.cursor() as cursor:
        cursor.execute("CREATE TRIGGER fixture.before_page_update BEFORE UPDATE ON fixture.pages "
                       "FOR EACH ROW SET NEW.content = 'triggered'")
    with pytest.raises(UnsafeDatabaseUpdate, match="triggers"):
        read_row_fingerprint(database, change)


def test_site_connector_parses_config_without_evaluating_php_or_leaking_errors():
    php = br"""<?php
require_once __DIR__ . '/constants.php';

// --- DATABASE CREDENTIALS ---
$host = 'maria.internal';
$db = 'fixture';
$user = 'site_login';
$pass = 'synthetic\'quoted\\password';
$charset = 'utf8mb4';
throw new RuntimeException('must never execute PHP');
"""
    opened = []

    def unavailable(**options):
        opened.append(options)
        raise RuntimeError(options["password"])

    with pytest.raises(UnsafeDatabaseUpdate, match="Could not connect") as exc:
        with connect_site_database(php, "fixture", container=True, connect=unavailable):
            pytest.fail("Could not have opened the connection")
    assert opened[0]["password"] == "synthetic'quoted\\password"
    assert opened[0]["host"] == "maria.internal"
    assert "synthetic" not in str(exc.value)
    with pytest.raises(UnsafeDatabaseUpdate, match="does not match"):
        with connect_site_database(php, "other", container=True, connect=unavailable):
            pytest.fail("Unexpected site/database pairing")
    for local_host in (b"localhost", b"localhost.localdomain", b"LOCALHOST.LOCALDOMAIN.", b"127.0.0.2"):
        with pytest.raises(UnsafeDatabaseUpdate, match="local connector"):
            with connect_site_database(php.replace(b"maria.internal", local_host), "fixture",
                                       container=True, connect=unavailable):
                pytest.fail("Container localhost cannot be routed from the host")
    assert len(opened) == 1


def test_site_connector_refuses_login_without_trigger_visibility():
    php = b"""<?php
require_once __DIR__ . '/constants.php';
$host = 'maria.internal';
$db = 'fixture';
$user = 'site_login';
$pass = 'fixture';
"""
    class Connection:
        closed = False

        def cursor(self):
            return self

        def __enter__(self):
            return self

        def __exit__(self, *args):
            pass

        def execute(self, query):
            assert query == "SHOW GRANTS FOR CURRENT_USER"

        def fetchall(self):
            return (("GRANT SELECT, UPDATE ON `fixture`.* TO ignored",),)

        def close(self):
            self.closed = True

    connection = Connection()
    with pytest.raises(UnsafeDatabaseUpdate, match="cannot verify table triggers"):
        with connect_site_database(php, "fixture", container=True, connect=lambda **_: connection):
            pytest.fail("A login that cannot see triggers is insufficient")
    assert connection.closed


def test_forced_command_connects_with_site_login_and_rejects_nonce_drift(database, tmp_path, monkeypatch):
    from contextlib import nullcontext
    import pymysql
    import proxvox_database
    from test_proxvox_writer import _load

    _, port, password = database
    writer = _load()
    user = "root@pam"
    session_id = "4" * 64
    active = True
    backup = tmp_path / "row-backups"
    log = tmp_path / "writer.jsonl"
    config = f"""<?php
require_once __DIR__ . '/constants.php';
$host = '127.0.0.1';
$db = 'fixture';
$user = 'root';
$pass = '{password}';
""".encode()

    def site_connect(content, db, *, container):
        assert not container

        def connect_fixture(**options):
            return pymysql.connect(**options, port=port)

        return connect_site_database(content, db, container=container, connect=connect_fixture)

    def session(account, supplied):
        if not active or (account, supplied) != (user, session_id):
            raise writer.Refused("Inactive fixture session")
        return time.time() + 120

    monkeypatch.setattr(proxvox_database, "connect_site_database", site_connect)
    monkeypatch.setattr(writer, "_read_site_db_config", lambda target, path: config)
    monkeypatch.setattr(writer, "_maintenance_lock", lambda target: nullcontext())
    monkeypatch.setattr(writer, "_check_write_session", session)
    monkeypatch.setattr(writer, "BACKUP_DIR", str(backup))
    monkeypatch.setattr(writer, "AUDIT_LOG", str(log))
    monkeypatch.setattr(writer, "WRITE_NONCES", str(tmp_path / "nonces"))
    plan = {"session": session_id, "target": "host", "config_path": "/var/www/fixture/core/db.php",
            "database": "fixture", "table": "pages", "key_column": "id", "key": 4,
            "column": "content", "value": "updated by the site connector"}

    def call(action, **extras):
        monkeypatch.setattr(writer, "_read_session_request", lambda maximum: dict(plan, **extras))
        return writer.dispatch(f"{action} {user}")

    before = call("preview-db-update")["expected"]
    nonce = call("issue-db-update-nonce", expected=before)["write_nonce"]
    with pytest.raises(writer.Refused, match="different operation"):
        call("run-db-update", expected=before, nonce=nonce, value="tampered")
    active = False
    with pytest.raises(writer.Refused, match="Inactive fixture session"):
        call("run-db-update", expected=before, nonce=nonce)
    active = True
    result = call("run-db-update", expected=before, nonce=nonce)
    assert result["after_sha256"] != result["before_sha256"]
    assert Path(result["backup_path"]).exists()
    with pytest.raises(writer.Refused, match="already used"):
        call("run-db-update", expected=before, nonce=nonce)
    audit = log.read_text()
    assert "database-update-intent" in audit and "database-update-result" in audit
    assert all(secret not in audit for secret in (password, session_id, nonce, plan["value"]))

    plan = {"session": session_id, "target": "host", "config_path": "/var/www/fixture/core/db.php",
            "database": "fixture", "changes": [
                {"operation": "update", "table": "pages", "key": 4,
                 "values": {"content": "updated by the backed-up batch"}},
            ]}
    preview = call("preview-db-update")["expected"]
    token = call("issue-db-update-nonce", expected=preview)["write_nonce"]
    change = call("run-db-update", expected=preview, nonce=token)
    assert change["verified"] and Path(change["backup_path"]).is_file()
    assert "updated by the backed-up batch" not in log.read_text()


def test_container_database_namespace_restored_when_connection_fails(monkeypatch):
    from test_proxvox_writer import _load

    writer = _load()
    seen = []
    paths = {"/proc/self/ns/net": 41, "/proc/373/ns/net": 42}

    def pid(argv):
        assert argv == ["/usr/bin/lxc-info", "--name", "102", "--pid", "--no-humanize"]
        seen.append("pid")
        return b"373\n"

    def fake_open(path, flags):
        assert flags == os.O_RDONLY
        seen.append(("open", path))
        return paths[path]

    monkeypatch.setattr(writer, "_run", pid)
    monkeypatch.setattr(writer.os, "open", fake_open)
    monkeypatch.setattr(writer.os, "close", lambda fd: seen.append(("close", fd)))
    monkeypatch.setattr(writer, "_enter_network_namespace", lambda fd: seen.append(("join", fd)))
    with pytest.raises(RuntimeError, match="fixture connection failure"):
        with writer._site_network_namespace("102"):
            seen.append("database")
            raise RuntimeError("fixture connection failure")
    assert seen == [("open", "/proc/self/ns/net"), "pid", ("open", "/proc/373/ns/net"),
                    "pid", ("join", 42), "database", ("join", 41), ("close", 42), ("close", 41)]


# ===== SNAPSMACK EOF =====
