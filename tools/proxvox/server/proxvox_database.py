"""Transactional MariaDB row-update core for an attested PROX VOX action.

# SNAPSMACK_EOF_HEADER
# Last non-empty line must be the canonical SNAPSMACK EOF marker.
"""

from contextlib import contextmanager
from dataclasses import dataclass
from datetime import datetime
import hashlib
import json
import os
from pathlib import Path
import re
import secrets
import stat
import sys


class UnsafeDatabaseUpdate(ValueError):
    """The target cannot be limited to an inspectable, restorable row."""


_PHP_LITERAL = r"'((?:[^'\\\r\n]|\\['\\])*)'"
_CREDENTIAL_STANZA = re.compile(
    r"(?m)^[ \t]*require_once\s+__DIR__\s*\.\s*'/constants\.php';[ \t]*\r?$"
    + r"(?:\n[ \t]*(?://[^\r\n]*)?\r?$)*"
    + "".join(
        rf"\n[ \t]*\${name}[ \t]*=[ \t]*{_PHP_LITERAL};[ \t]*\r?$"
        for name in ("host", "db", "user", "pass")
    )
)
_SETTING_ASSIGNMENT = re.compile(r"(?m)^[ \t]*\$(host|db|user|pass)[ \t]*=")


def _site_login(content, database):
    """Read installer-generated literals only. Never evaluate the site's PHP."""
    try:
        php = content.decode("utf-8")
    except UnicodeError:
        raise UnsafeDatabaseUpdate("The site database config is not readable UTF-8.") from None
    stanza = _CREDENTIAL_STANZA.search(php)
    if stanza is None or _SETTING_ASSIGNMENT.findall(php) != ["host", "db", "user", "pass"]:
        raise UnsafeDatabaseUpdate("The site database config does not use supported literal settings.")
    host, configured, user, password = (
        re.sub(r"\\(['\\])", r"\1", literal) for literal in stanza.groups()
    )
    if configured != database:
        raise UnsafeDatabaseUpdate("The selected site's database does not match the requested database.")
    if not user or not re.fullmatch(r"[a-zA-Z0-9.-]+", host):
        raise UnsafeDatabaseUpdate("The site database endpoint is not supported.")
    return host, user, password


def _database_connector():
    runtime = Path(__file__).resolve().parent
    if runtime == Path("/usr/local/sbin"):
        wheel = runtime / "proxvox-pymysql.whl"
        checksum = "e169bed906168fffd0088925f45b3df024c2775c6fd128da0df773d47c458840"
        try:
            metadata = wheel.lstat()
            if (not stat.S_ISREG(metadata.st_mode) or metadata.st_uid != 0
                    or metadata.st_mode & 0o022 or metadata.st_size > 131072
                    or hashlib.sha256(wheel.read_bytes()).hexdigest() != checksum):
                raise OSError("invalid connector package")
        except OSError:
            raise UnsafeDatabaseUpdate("The pinned host MariaDB connector is missing or drifted.") from None
        sys.path.insert(0, str(wheel))
    try:
        import pymysql
    except ImportError:
        raise UnsafeDatabaseUpdate("The host MariaDB connector is not installed.") from None
    return pymysql.connect


@contextmanager
def connect_site_database(content, database, *, container, connect=None):
    """Use the site's existing login in memory and suppress driver diagnostics."""
    host, user, password = _site_login(content, database)
    del content
    endpoint = host.lower().rstrip(".")
    if container and (endpoint in {"localhost", "localhost.localdomain"} or endpoint.startswith("127.")):
        raise UnsafeDatabaseUpdate("This site's container-local database needs a local connector.")
    if connect is None:
        connect = _database_connector()

    try:
        connection = connect(host=host, user=user, password=password, database=database,
                             charset="utf8mb4", connect_timeout=10, read_timeout=20,
                             write_timeout=20, binary_prefix=True, autocommit=False)
    except Exception:
        raise UnsafeDatabaseUpdate("Could not connect using the site's database configuration.") from None
    finally:
        del password

    try:
        with connection.cursor() as cursor:
            cursor.execute("SHOW GRANTS FOR CURRENT_USER")
            grants = cursor.fetchall()
        scopes = {f"`{database}`.*", "*.*"}
        for row in grants:
            statement = row[0].partition(" TO ")[0]
            privileges, separator, scope = statement.removeprefix("GRANT ").partition(" ON ")
            if separator and scope in scopes and (
                privileges == "ALL PRIVILEGES" or "TRIGGER" in privileges.split(", ")
            ):
                break
        else:
            raise UnsafeDatabaseUpdate("The site's database login cannot verify table triggers.")
        yield connection
    finally:
        connection.close()


def _identifier(name):
    if not isinstance(name, str) or not re.fullmatch(r"[A-Za-z_][A-Za-z_0-9]{0,63}", name):
        raise UnsafeDatabaseUpdate("Invalid database identifier.")
    return f"`{name}`"


@dataclass(frozen=True)
class RowUpdate:
    database: str
    table: str
    key_column: str
    key: int
    column: str
    value: str

    def __post_init__(self):
        for name in (self.database, self.table, self.key_column, self.column):
            _identifier(name)
        if self.database.lower() in {"mysql", "sys", "information_schema", "performance_schema"}:
            raise UnsafeDatabaseUpdate("System catalogs cannot use the row writer.")
        if self.column.lower() == self.key_column.lower():
            raise UnsafeDatabaseUpdate("A row update cannot change its primary key.")
        if re.search(r"password|passwd|secret|token|credential|private_key|api_key", self.column, re.I):
            raise UnsafeDatabaseUpdate("Credential columns cannot use the row writer.")
        if type(self.key) is not int or not isinstance(self.value, str):
            raise UnsafeDatabaseUpdate("A row update needs an integer key and a text value.")

    @property
    def subject(self):
        return f"{_identifier(self.database)}.{_identifier(self.table)}"

    @property
    def statement(self):
        return (f"UPDATE {self.subject} SET {_identifier(self.column)}=%s "
                f"WHERE {_identifier(self.key_column)}=%s")

    @property
    def parameters(self):
        return self.value, self.key

    def audit_record(self):
        encoded = json.dumps(self.parameters, ensure_ascii=True, separators=(",", ":"))
        return {"sql_template": self.statement,
                "parameters_sha256": hashlib.sha256(encoded.encode("ascii")).hexdigest()}


def _validate_table(cursor, change):
    target = change.database, change.table
    cursor.execute(
        "SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=%s AND TABLE_NAME=%s",
        target,
    )
    if cursor.fetchone() != ("InnoDB",):
        raise UnsafeDatabaseUpdate("Expected an InnoDB base table.")
    cursor.execute(
        "SELECT COLUMN_NAME FROM information_schema.KEY_COLUMN_USAGE "
        "WHERE TABLE_SCHEMA=%s AND TABLE_NAME=%s AND CONSTRAINT_NAME='PRIMARY' "
        "ORDER BY ORDINAL_POSITION", target,
    )
    if cursor.fetchall() != ((change.key_column,),):
        raise UnsafeDatabaseUpdate("Expected the specified column to be the sole primary key.")
    cursor.execute(
        "SELECT COLUMN_NAME, EXTRA FROM information_schema.COLUMNS "
        "WHERE TABLE_SCHEMA=%s AND TABLE_NAME=%s", target,
    )
    columns = dict(cursor.fetchall())
    if change.column not in columns or any(
        "on update" in extra.lower() or "generated" in extra.lower()
        for extra in columns.values()
    ):
        raise UnsafeDatabaseUpdate("Automatic or ambiguous column changes require a wider backup.")
    cursor.execute(
        "SELECT COUNT(*) FROM information_schema.TRIGGERS "
        "WHERE EVENT_OBJECT_SCHEMA=%s AND EVENT_OBJECT_TABLE=%s", target,
    )
    if cursor.fetchone()[0]:
        raise UnsafeDatabaseUpdate("Tables with triggers require a wider backup.")
    cursor.execute(
        "SELECT COUNT(*) FROM information_schema.KEY_COLUMN_USAGE "
        "WHERE REFERENCED_TABLE_SCHEMA=%s AND REFERENCED_TABLE_NAME=%s AND REFERENCED_COLUMN_NAME=%s",
        (*target, change.column),
    )
    if cursor.fetchone()[0]:
        raise UnsafeDatabaseUpdate("Referenced foreign-key columns require a wider backup.")
    # A site login may not see foreign keys owned by another schema. An unindexed
    # column cannot be the referenced side of a MariaDB foreign key.
    cursor.execute(
        "SELECT COUNT(*) FROM information_schema.STATISTICS "
        "WHERE TABLE_SCHEMA=%s AND TABLE_NAME=%s AND COLUMN_NAME=%s",
        (*target, change.column),
    )
    if cursor.fetchone()[0]:
        raise UnsafeDatabaseUpdate("Indexed columns require a wider backup.")


def _locked_row(cursor, change):
    cursor.execute(
        f"SELECT * FROM {change.subject} WHERE {_identifier(change.key_column)}=%s FOR UPDATE",
        (change.key,),
    )
    rows = cursor.fetchall()
    if len(rows) != 1:
        raise UnsafeDatabaseUpdate("Expected exactly one row at that primary key.")
    columns = tuple(field[0] for field in cursor.description)
    return columns, rows[0]


def _snapshot(cursor, change, columns, values):
    names = ", ".join(_identifier(name) for name in columns)
    marks = ", ".join(["%s"] * len(columns))
    statement = cursor.mogrify(f"INSERT INTO {change.subject} ({names}) VALUES ({marks});", values)
    digest = hashlib.sha256(statement.encode("utf-8", "surrogatepass")).hexdigest()
    return statement, digest


def _backup(directory, snapshot, restore):
    payload = json.dumps({"snapshot_insert": snapshot, "restore_update": restore},
                         ensure_ascii=True).encode("ascii")
    return _backup_bytes(directory, "row", payload)


def _backup_bytes(directory, prefix, payload):
    directory = Path(directory)
    metadata = directory.lstat()
    if not stat.S_ISDIR(metadata.st_mode) or (
        os.name == "posix" and (metadata.st_uid != os.geteuid() or metadata.st_mode & 0o077)
    ):
        raise UnsafeDatabaseUpdate("The backup directory must be private.")
    name = f"{prefix}-{secrets.token_hex(16)}.json"
    fd = os.open(directory / name, os.O_WRONLY | os.O_CREAT | os.O_EXCL, 0o600)
    with os.fdopen(fd, "wb") as out:
        out.write(payload)
        out.flush()
        os.fsync(out.fileno())
    if os.name == "posix":
        directory_fd = os.open(directory, os.O_RDONLY | os.O_DIRECTORY)
        try:
            os.fsync(directory_fd)
        finally:
            os.close(directory_fd)
    return str(directory / name), hashlib.sha256(payload).hexdigest()


def read_row_fingerprint(connection, change):
    """Preview a row without an open transaction or persistent mutation."""
    connection.begin()
    try:
        with connection.cursor() as cursor:
            _validate_table(cursor, change)
            columns, row = _locked_row(cursor, change)
            _validate_table(cursor, change)
            return _snapshot(cursor, change, columns, row)[1]
    finally:
        connection.rollback()


def apply_row_update(connection, change, expected, backup_directory, *, attest, record_intent):
    """Write one locked row after a durable backup and the caller's audit gate.

    The connector must have complete metadata visibility for the target schema.
    In particular, it must be able to see triggers on the table.
    """
    connection.begin()
    try:
        with connection.cursor() as cursor:
            _validate_table(cursor, change)
            columns, row = _locked_row(cursor, change)
            _validate_table(cursor, change)
            snapshot, before = _snapshot(cursor, change, columns, row)
            if expected != before:
                raise UnsafeDatabaseUpdate("Database row changed since preview.")
            position = columns.index(change.column)
            restore = cursor.mogrify(change.statement + ";", (row[position], change.key))
            path, digest = _backup(backup_directory, snapshot, restore)
            detail = dict(change.audit_record(), before_sha256=before,
                          backup_path=path, backup_sha256=digest)
            record_intent(detail)
            attest()
            cursor.execute(change.statement, change.parameters)
            after_columns, after_row = _locked_row(cursor, change)
            expected_values = list(row)
            expected_values[position] = change.value
            if after_columns != columns or after_row != tuple(expected_values):
                raise UnsafeDatabaseUpdate("The resulting row did not match the authorized update.")
            _, after = _snapshot(cursor, change, after_columns, after_row)
        # A revoke during execution can still prevent a transactional write from committing.
        attest()
        connection.commit()
        return dict(detail, after_sha256=after)
    except BaseException:
        connection.rollback()
        raise


def _batch_json(value):
    return json.dumps(value, ensure_ascii=True, separators=(",", ":"), sort_keys=True).encode("ascii")


def _batch_value(value, labels):
    if value is None or type(value) in (int, str):
        return
    if isinstance(value, dict) and set(value) == {"insert_id", "before", "after"}:
        if (type(value["insert_id"]) is str and value["insert_id"] in labels
                and type(value["before"]) is str and type(value["after"]) is str):
            return
    raise UnsafeDatabaseUpdate("Use literal values or refer to a previous inserted ID.")


def _batch_column(column):
    _identifier(column)
    if re.search(r"password|passwd|secret|token|credential|private_key|api_key", column, re.I):
        raise UnsafeDatabaseUpdate("Credential columns cannot use the database writer.")


@dataclass(frozen=True)
class DatabaseBatch:
    database: str
    changes: list

    def __post_init__(self):
        _identifier(self.database)
        if self.database.lower() in {"mysql", "sys", "information_schema", "performance_schema"}:
            raise UnsafeDatabaseUpdate("System catalogs cannot use the database writer.")
        if not isinstance(self.changes, list) or not 1 <= len(self.changes) <= 100:
            raise UnsafeDatabaseUpdate("A database batch must contain one to 100 changes.")
        labels = set()
        for change in self.changes:
            if not isinstance(change, dict):
                raise UnsafeDatabaseUpdate("Invalid database change.")
            operation = change.get("operation")
            required = {"operation", "table", "values"}
            if operation == "update":
                required |= {"key"}
            elif operation != "insert":
                raise UnsafeDatabaseUpdate("Database batches support inserts and updates.")
            optional = {"save_id"} if operation == "insert" else {"match"}
            if required - change.keys() or change.keys() - required - optional:
                raise UnsafeDatabaseUpdate("Invalid database change fields.")
            _identifier(change["table"])
            values = change["values"]
            if not isinstance(values, dict) or not values:
                raise UnsafeDatabaseUpdate("A database change needs at least one column.")
            for column, value in values.items():
                _batch_column(column)
                _batch_value(value, labels)
            if operation == "update" and type(change["key"]) not in (int, str):
                raise UnsafeDatabaseUpdate("An update needs a literal primary key.")
            if "match" in change:
                if not isinstance(change["match"], dict) or not change["match"]:
                    raise UnsafeDatabaseUpdate("Use named columns to confirm a row's identity.")
                for column, value in change["match"].items():
                    _batch_column(column)
                    if value is not None and type(value) not in (int, str):
                        raise UnsafeDatabaseUpdate("A row identity check needs literal values.")
            if "save_id" in change:
                label = change["save_id"]
                _identifier(label)
                if label in labels:
                    raise UnsafeDatabaseUpdate("Inserted ID labels must be unique.")
                labels.add(label)

    def audit_record(self):
        return {
            "tables": sorted({change["table"] for change in self.changes}),
            "changes": len(self.changes),
            "plan_sha256": hashlib.sha256(_batch_json(self.changes)).hexdigest(),
        }


def _batch_metadata(cursor, database, table):
    target = database, table
    cursor.execute(
        "SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=%s AND TABLE_NAME=%s", target,
    )
    if cursor.fetchone() != ("InnoDB",):
        raise UnsafeDatabaseUpdate("Database batches require InnoDB base tables.")
    cursor.execute(
        "SELECT COLUMN_NAME FROM information_schema.KEY_COLUMN_USAGE "
        "WHERE TABLE_SCHEMA=%s AND TABLE_NAME=%s AND CONSTRAINT_NAME='PRIMARY' ORDER BY ORDINAL_POSITION",
        target,
    )
    primary = cursor.fetchall()
    if len(primary) != 1:
        raise UnsafeDatabaseUpdate("A database batch requires a sole primary key in each table.")
    cursor.execute(
        "SELECT COLUMN_NAME, EXTRA FROM information_schema.COLUMNS "
        "WHERE TABLE_SCHEMA=%s AND TABLE_NAME=%s ORDER BY ORDINAL_POSITION", target,
    )
    columns = dict(cursor.fetchall())
    if any("generated" in extra.lower() for extra in columns.values()):
        raise UnsafeDatabaseUpdate("Generated columns require a separate restore plan.")
    cursor.execute(
        "SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE EVENT_OBJECT_SCHEMA=%s AND EVENT_OBJECT_TABLE=%s",
        target,
    )
    if cursor.fetchone()[0]:
        raise UnsafeDatabaseUpdate("Tables with triggers require a separate restore plan.")
    return primary[0][0], columns


def _batch_snapshot(cursor, batch):
    schema = _identifier(batch.database)
    tables = {}
    budget = 32 * 1024 * 1024
    for table in batch.audit_record()["tables"]:
        subject = f"{schema}.{_identifier(table)}"
        key, columns = _batch_metadata(cursor, batch.database, table)
        # Lock the complete primary-key range for this snapshot and the write.
        fields = ", ".join(map(_identifier, columns))
        cursor.execute(f"SELECT {fields} FROM {subject} ORDER BY {_identifier(key)} FOR UPDATE")
        statements = []
        keys = set()
        key_position = tuple(columns).index(key)
        for row in cursor:
            marks = ", ".join("UNHEX(%s)" if isinstance(value, bytes) else "%s" for value in row)
            arguments = tuple(value.hex() if isinstance(value, bytes) else value for value in row)
            line = cursor.mogrify(f"INSERT INTO {subject} ({fields}) VALUES ({marks});", arguments)
            budget -= len(_batch_json(line)) + 1
            if budget < 0:
                raise UnsafeDatabaseUpdate("The table snapshot exceeds the batch backup limit.")
            statements.append(line)
            keys.add(row[key_position])
        if (key, columns) != _batch_metadata(cursor, batch.database, table):
            raise UnsafeDatabaseUpdate("The table schema changed during preview.")
        cursor.execute(f"SHOW CREATE TABLE {subject}")
        ddl = cursor.fetchone()[1]
        tables[table] = {"primary": key, "columns": columns, "schema": ddl,
                         "snapshot_inserts": statements, "keys": keys}
    for change in batch.changes:
        state = tables[change["table"]]
        if change["values"].keys() - state["columns"].keys():
            raise UnsafeDatabaseUpdate("The database change mentions an unknown column.")
        key = state["primary"]
        if change["operation"] == "update":
            if key in change["values"] or change["key"] not in state["keys"]:
                raise UnsafeDatabaseUpdate("An update must match an existing row without changing its key.")
            match = change.get("match")
            if match:
                if match.keys() - state["columns"].keys():
                    raise UnsafeDatabaseUpdate("The row identity check mentions an unknown column.")
                cols = ", ".join(map(_identifier, match))
                subject = f"{schema}.{_identifier(change['table'])}"
                cursor.execute(f"SELECT {cols} FROM {subject} WHERE {_identifier(key)}=%s",
                               (change["key"],))
                if cursor.fetchone() != tuple(match.values()):
                    raise UnsafeDatabaseUpdate("The current database row does not match its required identity.")
            for column in change["values"]:
                cursor.execute(
                    "SELECT COUNT(*) FROM information_schema.KEY_COLUMN_USAGE "
                    "WHERE REFERENCED_TABLE_SCHEMA=%s AND REFERENCED_TABLE_NAME=%s AND REFERENCED_COLUMN_NAME=%s",
                    (batch.database, change["table"], column),
                )
                if cursor.fetchone()[0]:
                    raise UnsafeDatabaseUpdate("Referenced columns require a separate restore plan.")
        elif "save_id" in change and (
            "auto_increment" not in state["columns"][key].lower() or key in change["values"]
        ):
            raise UnsafeDatabaseUpdate("Saving an inserted ID requires an auto-increment primary key.")
    return tables


def _batch_readback_matches(stored, supplied):
    if isinstance(stored, datetime) and isinstance(supplied, str):
        # PyMySQL decodes DATETIME/TIMESTAMP, but the request carries SQL text.
        # Compare the exact date, time and fractional seconds, without rounding.
        if not re.fullmatch(r"[0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}:[0-9]{2}(?:\.[0-9]{1,6})?", supplied):
            return False
        try:
            return stored == datetime.fromisoformat(supplied)
        except ValueError:
            return False
    return stored == supplied


def _batch_write_rows(cursor, batch, tables):
    insert_ids = {}
    schema = _identifier(batch.database)
    for change in batch.changes:
        table = change["table"]
        subject = f"{schema}.{_identifier(table)}"
        primary = tables[table]["primary"]
        values = {
            column: (value["before"] + str(insert_ids[value["insert_id"]]) + value["after"]
                     if isinstance(value, dict) else value)
            for column, value in change["values"].items()
        }
        if change["operation"] == "insert":
            columns = ", ".join(map(_identifier, values))
            marks = ", ".join(["%s"] * len(values))
            cursor.execute(f"INSERT INTO {subject} ({columns}) VALUES ({marks})", tuple(values.values()))
            key = values.get(primary, cursor.lastrowid)
            if "save_id" in change:
                insert_ids[change["save_id"]] = key
        else:
            key = change["key"]
            assignments = ", ".join(f"{_identifier(column)}=%s" for column in values)
            cursor.execute(f"UPDATE {subject} SET {assignments} WHERE {_identifier(primary)}=%s",
                           (*values.values(), key))
        # Compare row values before commit, in the same transaction and locks.
        columns = ", ".join(map(_identifier, values))
        cursor.execute(f"SELECT {columns} FROM {subject} WHERE {_identifier(primary)}=%s", (key,))
        row = cursor.fetchone()
        if row is None or not all(_batch_readback_matches(stored, supplied)
                                  for stored, supplied in zip(row, values.values(), strict=True)):
            raise UnsafeDatabaseUpdate("The database change did not match its readback.")
    return insert_ids


def run_database_batch(connection, batch, expected=None, backup_directory=None, *,
                       attest=None, record_intent=None):
    """Preview or apply a whole batch with a durable snapshot before any write."""
    committed = False
    try:
        with connection.cursor() as cursor:
            cursor.execute("SET TRANSACTION ISOLATION LEVEL REPEATABLE READ")
            connection.begin()
            tables = _batch_snapshot(cursor, batch)
            payload = _batch_json({
                "database": batch.database,
                "tables": {name: {key: value for key, value in table.items() if key != "keys"}
                           for name, table in tables.items()},
            })
            digest = hashlib.sha256(payload).hexdigest()
            detail = dict(batch.audit_record(), snapshot_sha256=digest)
            fingerprint = hashlib.sha256(_batch_json(detail)).hexdigest()
            if expected is None:
                return {"expected": fingerprint, **detail}
            if expected != fingerprint:
                raise UnsafeDatabaseUpdate("Database tables or plan changed since preview.")
            path, checksum = _backup_bytes(backup_directory, "tables", payload)
            if checksum != hashlib.sha256(Path(path).read_bytes()).hexdigest():
                raise UnsafeDatabaseUpdate("The database backup did not match its readback.")
            detail.update(backup_path=path, backup_sha256=checksum)
            record_intent(detail)
            attest()
            insert_ids = _batch_write_rows(cursor, batch, tables)
        attest()
        connection.commit()
        committed = True
        return dict(detail, insert_ids=insert_ids, verified=True)
    finally:
        if not committed:
            connection.rollback()


# ===== SNAPSMACK EOF =====
