# SNAPSMACK_EOF_HEADER
"""Run the Windows admin pixel gate against a fresh loopback CMS and database."""

import argparse
from contextlib import ExitStack
from pathlib import Path
import os
import secrets
import shutil
import socket
import subprocess
import tempfile
import time

import pymysql
from PIL import Image


def wait_for_connection(connect):
    deadline = time.monotonic() + 20
    while time.monotonic() < deadline:
        try:
            return connect()
        except (OSError, pymysql.MySQLError):
            time.sleep(0.1)
    raise RuntimeError("Loopback fixture failed to start")


def stop(process):
    if process.poll() is None:
        process.terminate()
        process.wait(timeout=10)


def run(args):
    root = Path(__file__).resolve().parents[2]
    origin = "https://127.0.0.1:18443"
    apache = args.apache.resolve()
    php = args.php.resolve()
    maria = args.mariadb.resolve()
    output = args.output.resolve()
    env = dict(os.environ, PATH=str(php) + os.pathsep + os.environ["PATH"],
               http_proxy="http://127.0.0.1:1", https_proxy="http://127.0.0.1:1",
               ALL_PROXY="http://127.0.0.1:1", NO_PROXY="127.0.0.1,localhost")

    # Fail before building anything if the canonical test address is in use.
    with socket.socket() as probe:
        probe.bind(("127.0.0.1", 18443))
    with tempfile.TemporaryDirectory(prefix="snapsmack-admin-pixels-") as temp, ExitStack() as stack:
        runtime = Path(temp)
        site = runtime / "site"
        site.mkdir()
        files = subprocess.check_output(
            ["git", "ls-files", "-z", "--", "*.php", "assets", "core", "skins"],
            cwd=root,
        ).decode().split("\0")
        for name in filter(None, files):
            if "/" in name and name.split("/", 1)[0] not in {"assets", "core", "skins"}:
                continue
            target = site / name
            target.parent.mkdir(parents=True, exist_ok=True)
            shutil.copy2(root / name, target)
        uploads = site / "img_uploads"
        uploads.mkdir(exist_ok=True)
        Image.new("RGB", (320, 220), (210, 110, 40)).save(uploads / "fixture.jpg")
        Image.new("RGB", (80, 55), (210, 110, 40)).save(uploads / "fixture-thumb.jpg")
        shutil.copy2(root / "core" / "htaccess-template", site / ".htaccess")

        with socket.socket() as probe:
            probe.bind(("127.0.0.1", 0))
            dbport = probe.getsockname()[1]
        secret = secrets.token_hex(24)
        password = secrets.token_hex(24)
        database = runtime / "db"
        database.mkdir()
        subprocess.run([str(maria / "mariadb-install-db.exe"), f"--datadir={database}",
                        f"--port={dbport}", f"--password={secret}", "--silent"], check=True)
        db = subprocess.Popen([str(maria / "mariadbd.exe"), f"--defaults-file={database / 'my.ini'}",
                               "--bind-address=127.0.0.1"], stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
        stack.callback(stop, db)
        conn = wait_for_connection(lambda: pymysql.connect(
            host="127.0.0.1", port=dbport, user="root", password=secret, autocommit=True,
        ))
        stack.callback(conn.close)
        with conn.cursor() as cursor:
            cursor.execute("CREATE DATABASE admin_fixture")
        with (root / "database/schema/snapsmack_canonical.sql").open("rb") as schema:
            subprocess.run([str(maria / "mariadb.exe"), "-h", "127.0.0.1", "-P", str(dbport),
                            "-u", "root", "admin_fixture"], stdin=schema,
                           env=dict(env, MYSQL_PWD=secret), check=True)
        conn.select_db("admin_fixture")
        salt = subprocess.check_output(
            [str(php / "php.exe"), "-r", "echo password_hash($argv[1], PASSWORD_BCRYPT);", password],
            text=True,
        )
        with conn.cursor() as cursor:
            cursor.execute("INSERT INTO snap_users(username,email,password_hash,user_role,preferred_skin) "
                           "VALUES ('fixture-owner','fixture-owner@example.test',%s,'admin','midnight-lime')", (salt,))
            cursor.executemany("INSERT INTO snap_settings(setting_key,setting_val) VALUES (%s,%s) "
                               "ON DUPLICATE KEY UPDATE setting_val=VALUES(setting_val)", {
                                   "site_url": origin + "/", "site_name": "Admin Fixture",
                                   "site_mode": "smackoneout", "active_skin": "comrade",
                                   "active_theme": "midnight-lime", "timezone": "America/Edmonton",
                                   "date_format": "Y-m-d", "last_update_check": "2099-01-01 00:00:00",
                                   "fedi_enabled": "0", "fediverse_enabled": "0", "page_cache_enabled": "0",
                                   "login_slug": "fixture-admin-entry",
                                   "login_slug_chosen_at": "2026-09-20 00:00:00",
                               }.items())
            cursor.execute("INSERT INTO snap_images (id,img_title,img_slug,img_date,img_file,img_thumb_aspect) "
                           "VALUES (1,'Fixture photograph','fixture-first','2026-09-20 12:00:00',%s,%s),"
                           "(2,'Second photograph','fixture-second','2026-09-21 12:00:00',%s,%s)",
                           ("img_uploads/fixture.jpg", "img_uploads/fixture-thumb.jpg") * 2)
            cursor.execute("INSERT INTO snap_assets (asset_name,asset_path) VALUES ('Fixture graphic',%s)",
                           ("img_uploads/fixture.jpg",))

        (site / "core/db.php").write_text(
            "<?php\nrequire_once __DIR__ . '/constants.php';\n"
            f"$pdo=new PDO('mysql:host=127.0.0.1;port={dbport};dbname=admin_fixture','root','{secret}',"
            "[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,"
            "PDO::ATTR_EMULATE_PREPARES=>false]);\n", encoding="utf-8",
        )
        cert, key = runtime / "localhost.pem", runtime / "localhost-key.pem"
        subprocess.run([str(apache / "bin/openssl.exe"), "req", "-x509", "-nodes", "-newkey", "rsa:2048",
                        "-config", str(apache / "conf/openssl.cnf"), "-subj", "/CN=localhost",
                        "-addext", "subjectAltName=IP:127.0.0.1", "-days", "1",
                        "-keyout", str(key), "-out", str(cert)],
                       check=True, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
        modules = ("authz_core", "authz_host", "log_config", "mime", "dir", "rewrite",
                   "headers", "env", "alias", "ssl", "socache_shmcb")
        module_lines = "\n".join(f'LoadModule {name}_module "modules/mod_{name}.so"' for name in modules)
        (runtime / "php.ini").write_text(
            f'extension_dir="{php.as_posix()}/ext"\n'
            "extension=pdo_mysql\nextension=mbstring\nextension=openssl\nextension=curl\n"
            "extension=sodium\nextension=gd\nextension=fileinfo\nallow_url_fopen=0\n",
            encoding="utf-8",
        )
        conf = runtime / "httpd.conf"
        conf.write_text(f'''ServerRoot "{apache.as_posix()}"
ServerName localhost
Listen 127.0.0.1:18443
{module_lines}
LoadModule php_module "{php.as_posix()}/php8apache2_4.dll"
PHPIniDir "{runtime.as_posix()}"
TypesConfig conf/mime.types
DocumentRoot "{site.as_posix()}"
DirectoryIndex index.php
ErrorLog "{(runtime / 'apache-error.log').as_posix()}"
PidFile "{(runtime / 'httpd.pid').as_posix()}"
SSLEngine on
SSLCertificateFile "{cert.as_posix()}"
SSLCertificateKeyFile "{key.as_posix()}"
<Directory "{site.as_posix()}">
    AllowOverride All
    Require local
</Directory>
<FilesMatch "\\.php$">
    SetHandler application/x-httpd-php
</FilesMatch>
''', encoding="utf-8")
        httpd = subprocess.Popen([str(apache / "bin/httpd.exe"), "-f", str(conf)], env=env)
        stack.callback(stop, httpd)
        with wait_for_connection(lambda: socket.create_connection(("127.0.0.1", 18443), 0.2)):
            pass
        command = ["node", str(Path(__file__).with_name("admin-pixel-gate.cjs")), origin, str(output)]
        if args.candidate:
            command.append("--candidate")
        subprocess.run(command, env=dict(env, FIXTURE_PASSWORD=password), check=True, timeout=180)


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    for name in ("apache", "php", "mariadb", "output"):
        parser.add_argument(f"--{name}", type=Path, required=True)
    parser.add_argument("--candidate", action="store_true")
    run(parser.parse_args())


if __name__ == "__main__":
    main()
# ===== SNAPSMACK EOF =====
