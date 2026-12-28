"""Disposable, synthetic-only Presto migration rehearsal. Python 3.11+, PHP, optional Docker."""

import argparse
from contextlib import closing
import hashlib
import json
import os
from pathlib import Path
import re
import shutil
import sqlite3
import subprocess
import tempfile
import time
import uuid
import zipfile

PROJECT = Path(__file__).resolve().parents[2]
DATABASES = {"legacy": "presto_p5_legacy", "trial_a": "presto_p5_trial_a", "trial_b": "presto_p5_trial_b"}
SYNTHETIC_PASSWORD = "presto-synthetic-only"  # Only the disposable container.


def digest(path):
    with Path(path).open("rb") as stream:
        return hashlib.file_digest(stream, "sha256").hexdigest()


def run(args, *, env=None, input_bytes=None, stdin=None, stdout=subprocess.PIPE, timeout=300):
    result = subprocess.run(args, cwd=PROJECT, env=env, input=input_bytes, stdin=stdin,
                            stdout=stdout, stderr=subprocess.PIPE, timeout=timeout, check=False)
    if result.returncode:
        # Do not relay SQL, environment, command arguments, or application exception text.
        import re
        safe = re.search(rb"LAB_[a-z0-9_]+(?: [A-Za-z\\\\]+ [a-zA-Z0-9_.-]+:\d+)?", result.stderr or b"")
        detail = safe.group().decode("ascii") if safe else "details withheld"
        raise RuntimeError(f"{Path(args[0]).name} failed ({result.returncode}, {detail})")
    return result.stdout


def lab_env(root, stage, engine, port=None):
    env = os.environ.copy()
    env.update({"APP_ENV": "testing", "APP_DEBUG": "false", "APP_KEY": "base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=",
                "APP_URL": "http://localhost", "APP_CONFIG_CACHE": str(root / "unused-config.php"),
                "PRESTO_MIGRATION_LAB": "1", "PRESTO_LAB_ROOT": str(root), "PRESTO_LAB_STAGE": stage,
                "DB_CONNECTION": "sqlite" if engine == "sqlite" else "mysql", "DB_URL": "", "DB_SOCKET": "",
                "DB_DATABASE": str(root / f"{stage}.sqlite") if engine == "sqlite" else DATABASES[stage],
                "DB_HOST": "127.0.0.1", "DB_PORT": str(port or 0), "PRESTO_LAB_PORT": str(port or 0),
                "DB_USERNAME": "root", "DB_PASSWORD": SYNTHETIC_PASSWORD,
                "CACHE_STORE": "array", "SESSION_DRIVER": "array", "QUEUE_CONNECTION": "sync", "MAIL_MAILER": "array",
                "PRESTO_CAONA_ENABLED": "false", "LABSMOBILE_ENABLED": "false"})
    return env


def lab(root, stage, engine, port, action):
    data = run([shutil.which("php") or "php", "tools/migration/lab.php", action], env=lab_env(root, stage, engine, port))
    return json.loads(data)


def check_sqlite(path):
    with closing(sqlite3.connect(f"file:{path.as_posix()}?mode=ro", uri=True)) as db:
        if db.execute("PRAGMA integrity_check").fetchone()[0] != "ok" or db.execute("PRAGMA foreign_key_check").fetchall():
            raise RuntimeError("SQLite integrity check failed")


def archive_assets(root):
    source = root / "legacy/assets/public"
    archive = root / "assets.zip"
    with zipfile.ZipFile(archive, "w", zipfile.ZIP_DEFLATED) as out:
        for path in sorted(source.rglob("*")):
            if path.is_file():
                out.write(path, path.relative_to(source).as_posix())
    return archive


def restore_assets(archive, target):
    # Only the known synthetic asset is admitted. Never extract arbitrary archive paths.
    with zipfile.ZipFile(archive) as data:
        if data.namelist() != ["settings/legacy-logo.png"]:
            raise RuntimeError("Unexpected synthetic asset archive")
        dest = target / "settings/legacy-logo.png"
        dest.parent.mkdir(parents=True, exist_ok=True)
        dest.write_bytes(data.read("settings/legacy-logo.png"))


class MariaDB:
    def __init__(self):
        self.name = "presto-p5-" + uuid.uuid4().hex
        self.token = uuid.uuid4().hex
        self.port = None
        self.started = False

    def __enter__(self):
        # CI can select a pre-pulled, digest-pinned image. Never pull implicitly.
        reference = os.environ.get("PRESTO_LAB_MARIADB_IMAGE", "mariadb:11.4")
        if reference != "mariadb:11.4" and not re.fullmatch(
                r"mariadb@sha256:[0-9a-f]{64}", reference):
            raise RuntimeError("Unrecognized MariaDB image reference")
        image = run(["docker", "image", "inspect", reference, "--format", "{{.Id}}"]).decode().strip()
        self.image = image
        env = os.environ.copy()
        env.update(MARIADB_ROOT_PASSWORD=SYNTHETIC_PASSWORD, MARIADB_ROOT_HOST="%")
        run(["docker", "run", "--detach", "--rm", "--pull=never", "--name", self.name,
             "--label", "presto.phase5.lab=" + self.token, "--publish", "127.0.0.1::3306",
             "--env", "MARIADB_ROOT_PASSWORD", "--env", "MARIADB_ROOT_HOST", image], env=env)
        self.started = True
        try:
            binding = run(["docker", "port", self.name, "3306/tcp"]).decode().strip()
            if not binding.startswith("127.0.0.1:") or "\n" in binding:
                raise RuntimeError("Unexpected MariaDB port binding")
            self.port = int(binding.rsplit(":", 1)[1])
            for _ in range(90):
                try:
                    self.sql("SELECT 1;")
                    break
                except RuntimeError:
                    time.sleep(1)
            else:
                raise RuntimeError("MariaDB startup timed out")
            for name in [*DATABASES.values(), "presto_phase1_audit_test"]:
                self.sql(f"CREATE DATABASE `{name}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;")
            self.sql("CREATE TABLE presto_phase5_lab_guard (token VARCHAR(32) NOT NULL); "
                     f"INSERT INTO presto_phase5_lab_guard VALUES ('{self.token}');", DATABASES["legacy"])
            self.version = self.sql("SELECT VERSION();").decode().strip().splitlines()[-1]
            if not self.version.startswith("11.4.") or "MariaDB" not in self.version:
                raise RuntimeError("MariaDB 11.4 required")
            return self
        except BaseException:
            self.__exit__(None, None, None)
            raise

    def __exit__(self, *_):
        if self.started:
            label = run(["docker", "inspect", "--format", '{{index .Config.Labels "presto.phase5.lab"}}', self.name]).decode().strip()
            if label != self.token:
                raise RuntimeError("Refusing to stop an unrecognized container")
            run(["docker", "stop", self.name], timeout=60)
            self.started = False

    def sql(self, sql, database=None, stdin=None):
        command = 'export MYSQL_PWD="$MARIADB_ROOT_PASSWORD"; exec mariadb --batch --skip-column-names --user=root'
        args = ["docker", "exec", "-i", self.name, "sh", "-c", command + (' "$1"' if database else ""), "sh"]
        if database:
            if database not in {*DATABASES.values(), "presto_phase1_audit_test"}:
                raise RuntimeError("Unrecognized database")
            args.append(database)
        return run(args, input_bytes=sql.encode() if stdin is None else None, stdin=stdin)

    def dump(self, path):
        command = ('export MYSQL_PWD="$MARIADB_ROOT_PASSWORD"; exec mariadb-dump --user=root '
                   '--single-transaction --quick --skip-lock-tables --hex-blob --order-by-primary '
                   '--skip-comments --tz-utc --no-tablespaces presto_p5_legacy')
        with path.open("wb") as out:
            run(["docker", "exec", self.name, "sh", "-c", command], stdout=out)

    def restore(self, path, stage):
        name = DATABASES[stage]
        count = self.sql(f"SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='{name}';").decode().strip()
        if count != "0":
            raise RuntimeError("Restore target is not empty")
        with path.open("rb") as source:
            self.sql("", name, source)


def sqlite_dump(root, path):
    with closing(sqlite3.connect(root / "legacy.sqlite")) as db, path.open("w", encoding="utf-8", newline="\n") as out:
        for line in db.iterdump():
            out.write(line + "\n")


def sqlite_restore(root, path, stage):
    dest = root / f"{stage}.sqlite"
    if dest.stat().st_size:
        raise RuntimeError("Restore target is not empty")
    with closing(sqlite3.connect(dest)) as db:
        db.executescript(path.read_text(encoding="utf-8"))
    check_sqlite(dest)


def compare(expected, actual, label):
    if expected != actual:
        different = [table for table in expected["tables"] if expected["tables"][table] != actual["tables"].get(table)]
        raise RuntimeError(f"{label}: reconciliation mismatch in {','.join(different) or 'schema'}")


def rehearse(engine, maria=None):
    started = time.perf_counter()
    with tempfile.TemporaryDirectory(prefix="presto-phase5-") as tmp:
        root = Path(tmp).resolve()
        (root / ".presto-lab").write_text("presto-synthetic-only", encoding="ascii")
        if maria:
            (root / ".presto-mariadb-guard").write_text(maria.token, encoding="ascii")
        if engine == "sqlite":
            for stage in DATABASES:
                (root / f"{stage}.sqlite").touch()
        port = maria.port if maria else None
        call = lambda stage, action: lab(root, stage, engine, port, action)
        seed = call("legacy", "seed")
        original = call("legacy", "snapshot")
        (root / "manifest.json").write_text(json.dumps(original["columns"]), encoding="utf-8")
        source_schema = call("legacy", "inventory")
        backup = root / "legacy.sql"
        backup_start = time.perf_counter()
        maria.dump(backup) if maria else sqlite_dump(root, backup)
        assets = archive_assets(root)
        backup_seconds = time.perf_counter() - backup_start
        backup_hash, asset_hash = digest(backup), digest(assets)
        asset_source_hash = digest(root / "legacy/assets/public/settings/legacy-logo.png")
        trials = {}
        for stage in ("trial_a", "trial_b"):
            t0 = time.perf_counter()
            if digest(backup) != backup_hash or digest(assets) != asset_hash:
                raise RuntimeError("Backup hash changed")
            maria.restore(backup, stage) if maria else sqlite_restore(root, backup, stage)
            restore_seconds = time.perf_counter() - t0
            restore_assets(assets, root / stage / "assets/public")
            compare(original, call(stage, "snapshot"), "restored source")
            t1 = time.perf_counter()
            checks = call(stage, "upgrade")
            upgrade_seconds = time.perf_counter() - t1
            migrated = call(stage, "snapshot")
            compare(original, migrated, "migrated source")
            if digest(root / stage / "assets/private/tenants/7001/settings/legacy-logo.png") != asset_source_hash:
                raise RuntimeError("Staged asset hash mismatch")
            target_schema = call(stage, "inventory")
            trials[stage] = {"restore_seconds": round(restore_seconds, 3), "upgrade_seconds": round(upgrade_seconds, 3),
                             "checks": checks, "asset_sha256": asset_source_hash, "reconciled": True}
        compare(original, call("legacy", "snapshot"), "unchanged source")
        second_backup = root / "legacy-recheck.sql"
        maria.dump(second_backup) if maria else sqlite_dump(root, second_backup)
        if digest(second_backup) != backup_hash or digest(root / "legacy/assets/public/settings/legacy-logo.png") != asset_source_hash:
            raise RuntimeError("Original source changed")
        if engine == "sqlite":
            check_sqlite(root / "legacy.sqlite")
        return {"engine": engine, "version": seed["database_version"],
                "backup_client_version": maria.version if maria else sqlite3.sqlite_version,
                "image_id": maria.image if maria else None, "backup_sha256": backup_hash, "assets_zip_sha256": asset_hash,
                "backup_seconds": round(backup_seconds, 3), "total_seconds": round(time.perf_counter() - started, 3),
                "source_unchanged": True, "source_logical_backup_unchanged": True, "tables": original["tables"],
                "rendered_contracts": original["rendered_contracts"], "trials": trials,
                "source_schema": source_schema, "target_schema": target_schema}


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--engine", choices=["sqlite", "mariadb", "both"], default="both")
    parser.add_argument("--report-dir", type=Path, help="Write sanitized synthetic evidence JSON here")
    args = parser.parse_args()
    for engine in (["sqlite", "mariadb"] if args.engine == "both" else [args.engine]):
        if engine == "mariadb":
            with MariaDB() as maria:
                report = rehearse(engine, maria)
        else:
            report = rehearse(engine)
        if args.report_dir:
            args.report_dir.mkdir(parents=True, exist_ok=True)
            (args.report_dir / f"phase-5-{engine}.json").write_text(json.dumps(report, indent=2) + "\n", encoding="utf-8")
        print(f"{engine}: two independent restores reconciled in {report['total_seconds']} s")


if __name__ == "__main__":
    main()
