"""Exercise the protected envelope and verifier with disposable synthetic fixtures only."""

import hashlib
from contextlib import closing
from datetime import datetime, timedelta, timezone
import io
import json
import os
from pathlib import Path
import re
import shutil
import sqlite3
import subprocess
import sys
import tarfile
import tempfile
import unittest
from unittest.mock import patch

PROJECT = Path(__file__).resolve().parents[2]
sys.path.insert(0, str(PROJECT))
from tools.migration.rehearse import lab  # Synthetic fixture and guarded lab only.

HERE = Path(__file__).resolve().parent
OPENSSL = os.environ.get("PRESTO_TEST_OPENSSL", "openssl")
sys.path.insert(0, str(HERE))
import capture
import restore
from envelope import windows_private


def run(args, data=None, ok=True):
    result = subprocess.run([str(x) for x in args], input=data, stdout=subprocess.PIPE,
                            stderr=subprocess.PIPE, cwd=PROJECT, timeout=120)
    if (result.returncode == 0) != ok:
        raise AssertionError(f"{Path(args[0]).name}: unexpected exit {result.returncode}; "
                             f"{result.stderr.decode(errors='replace')[:200]}")
    return result.stdout


def sha(data):
    return hashlib.sha256(data).hexdigest()


def private_test_directory(path):
    if os.name != "nt":
        return
    identity = subprocess.check_output(["whoami.exe", "/user", "/fo", "csv", "/nh"])
    sid = re.search(rb"S-1-\d+(?:-\d+)+", identity).group().decode("ascii")
    subprocess.run(["icacls.exe", str(path), "/inheritance:r", "/grant:r",
                    f"*{sid}:(OI)(CI)F", "*S-1-5-18:(OI)(CI)F", "*S-1-5-32-544:(OI)(CI)F"],
                   check=True, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
    windows_private(path)


class ProtectedRehearsal(unittest.TestCase):
    def test_capture_preserves_writer_recovery_window(self):
        now = datetime.now(timezone.utc)
        capture.require_window((now + timedelta(minutes=10)).isoformat(), 190)
        with self.assertRaises(ValueError):
            capture.require_window((now + timedelta(minutes=5)).isoformat(), 190)

    @unittest.skipUnless(os.name == "nt", "Windows ACL check")
    def test_windows_acl_rejects_shared_directory(self):
        with tempfile.TemporaryDirectory(prefix="presto-rehearsal-synthetic-") as directory:
            private_test_directory(directory)
            subprocess.run(["icacls.exe", directory, "/grant", "*S-1-1-0:(OI)(CI)R"],
                           check=True, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
            with self.assertRaises(ValueError):
                windows_private(directory)

    def test_mariadb_dump_version_formats(self):
        self.assertEqual(capture.dump_version("mysqldump Ver 10.19 Distrib 11.4.14-MariaDB, for Linux"), "11.4.14-MariaDB")
        self.assertEqual(capture.dump_version("mariadb-dump from 11.4.14-MariaDB, client 10.19 for Linux"), "11.4.14-MariaDB")
        with self.assertRaises(ValueError):
            capture.dump_version("unknown client")

    def test_restore_orchestration_with_fake_mariadb_client(self):
        # No network or database service is contacted. The real MariaDB path needs a separate test.
        with tempfile.TemporaryDirectory(prefix="presto-rehearsal-synthetic-") as directory:
            root = Path(directory)
            private_test_directory(root)
            cert, key, password, encrypted_key = (root / name for name in ("cert.pem", "key.pem", "pass.txt", "protected.pem"))
            run([OPENSSL, "req", "-x509", "-newkey", "rsa:3072", "-keyout", key, "-out", cert,
                 "-noenc", "-days", "1", "-subj", "/CN=Presto-synthetic"])
            password.write_text("synthetic-only\n")
            run([OPENSSL, "pkey", "-in", key, "-aes-256-cbc", "-passout", "file:" + str(password), "-out", encrypted_key])
            common = ["--certificate", cert, "--certificate-sha256", sha(cert.read_bytes())]
            envelope = [sys.executable, HERE / "envelope.py", "--openssl", OPENSSL]
            capture_dir = root / "capture"
            capture_dir.mkdir(mode=0o700)
            sql = b"CREATE TABLE clients (id INTEGER PRIMARY KEY); INSERT INTO clients VALUES (1);"
            archive = io.BytesIO()
            with tarfile.open(fileobj=archive, mode="w") as tar:
                entry = tarfile.TarInfo("storage/app/public/test.txt")
                entry.size = 3
                tar.addfile(entry, io.BytesIO(b"abc"))
            for name, content in (("database", sql), ("assets", archive.getvalue())):
                run([*envelope, "seal", *common, "--output", capture_dir / (name + ".cms")], content)
            receipt = {"source_identity_sha256": "a" * 64, "tables": {"clients": 1}, "asset_files": 1, "asset_bytes": 3,
                       "dump_version": "11.4.14-MariaDB", "logical_sha256": sha(b"logical-fixture"),
                       **{name + "_sha256": sha((capture_dir / (name + ".cms")).read_bytes()) for name in ("database", "assets")}}
            (capture_dir / "receipt.json").write_text(json.dumps(receipt))
            fake = root / "fake_client.py"
            fake.write_text('''import os, re, sqlite3, sys
args = sys.argv[1:]
if "--version" in args:
    print("Distrib 11.4.14-MariaDB")
elif os.environ["FAKE_KIND"] == "dump":
    sys.stdout.buffer.write(b"logical-fixture")
else:
    db = sqlite3.connect(os.environ["FAKE_DB"])
    query = next((a[10:] for a in args if a.startswith("--execute=")), None)
    if query and query.startswith("SELECT CONCAT_WS"):
        count = db.execute("SELECT COUNT(*) FROM sqlite_master WHERE type='table'").fetchone()[0]
        print("presto_rehearsal_test\\tlocal\\t1\\trehearser@localhost\\t" + str(count))
    elif query and "information_schema.TABLES" in query:
        print(db.execute("SELECT COUNT(*) FROM sqlite_master WHERE type='table'").fetchone()[0])
    elif query:
        for name in re.findall(r"SELECT '([a-z_]+)',COUNT", query):
            print(name + "\\t" + str(db.execute("SELECT COUNT(*) FROM " + name).fetchone()[0]))
    else:
        db.executescript(sys.stdin.buffer.read().decode())
    db.close()
''', encoding="utf-8")
            options, hmac_key = root / "client.cnf", root / "hmac.key"
            options.write_text("synthetic")
            hmac_key.write_bytes(os.urandom(32))
            config = {"driver": "mysql", "host": "127.0.0.1", "port": 12345, "database": "presto_rehearsal_test",
                "username": "rehearser", "server_hostname": "local", "server_id": "1", "current_user": "rehearser@localhost",
                "network_isolated": True, "client_options": str(options), "capture_dir": str(capture_dir),
                "receipt_sha256": sha((capture_dir / "receipt.json").read_bytes()), "source_identity_sha256": "a" * 64,
                "certificate": str(cert), "certificate_sha256": sha(cert.read_bytes()), "key": str(encrypted_key),
                "key_pass_file": str(password), "key_file": str(hmac_key), "openssl": OPENSSL, "mariadb": "fake-client",
                "mariadb_dump": "fake-dump", "max_archive_entries": 20, "max_archive_bytes": 1000}
            config_file = root / "clone.json"
            config_file.write_text(json.dumps(config))
            for path in (options, hmac_key, config_file):
                path.chmod(0o600)
            real_popen = subprocess.Popen
            def fake_popen(args, *positional, **kwargs):
                if args[0] in ("fake-client", "fake-dump"):
                    kind = "dump" if args[0] == "fake-dump" else "client"
                    args = [sys.executable, str(fake), *args[1:]]
                    kwargs["env"] = dict(os.environ, FAKE_KIND=kind, FAKE_DB=str(root / "fake.sqlite"))
                return real_popen(args, *positional, **kwargs)
            with patch.object(subprocess, "Popen", side_effect=fake_popen):
                restore.restore(config_file)
            self.assertEqual((root / "restored-assets/storage/app/public/test.txt").read_bytes(), b"abc")

    def test_encrypted_restore_migration_and_discrepancy(self):
        with tempfile.TemporaryDirectory(prefix="presto-phase5-") as lab_dir, \
                tempfile.TemporaryDirectory(prefix="presto-rehearsal-synthetic-") as private_dir:
            source, private = Path(lab_dir), Path(private_dir)
            private_test_directory(private)
            (source / ".presto-lab").write_text("presto-synthetic-only")
            (source / "legacy.sqlite").touch()
            lab(source, "legacy", "sqlite", None, "seed")
            cert, key = private / "cert.pem", private / "key.pem"
            run([OPENSSL, "req", "-x509", "-newkey", "rsa:3072", "-keyout", key,
                 "-out", cert, "-noenc", "-days", "1", "-subj", "/CN=Presto-synthetic"])
            cert_hash = sha(cert.read_bytes())
            common = ["--certificate", cert, "--certificate-sha256", cert_hash]
            envelope = [sys.executable, HERE / "envelope.py", "--openssl", OPENSSL]
            capture_config = {"certificate": str(cert), "certificate_sha256": cert_hash, "openssl": OPENSSL}
            with patch.object(capture, "SSH", [sys.executable, "-c", "import sys; sys.stdout.buffer.write(b'synthetic')"]):
                capture.sealed_stream("ignored", private / "stream.cms", capture_config)
            with patch.object(capture, "SSH", [sys.executable, "-c", "import sys; sys.stdout.buffer.write(b'partial'); sys.exit(3)"]):
                with self.assertRaises(ValueError):
                    capture.sealed_stream("ignored", private / "failed.cms.partial", capture_config)
            with patch.object(capture, "remote", side_effect=AssertionError("unexpected network")):
                with self.assertRaises(ValueError):
                    capture.capture({"approval_ref": "", "barrier_receipt": ""})

            with closing(sqlite3.connect(source / "legacy.sqlite")) as db:
                sql = "\n".join(db.iterdump()).encode()
            encrypted = private / "database.cms"
            run([*envelope, "seal", *common, "--output", encrypted], sql)
            self.assertNotIn(b"Synthetic owner", encrypted.read_bytes())
            encrypted_hash = sha(encrypted.read_bytes())
            self.assertEqual(run([*envelope, "check", *common, "--key", key, "--synthetic", "--input", encrypted,
                                  "--sha256", encrypted_hash]), b"")
            opening = [*envelope, "open", *common, "--key", key, "--synthetic", "--input", encrypted,
                       "--sha256", encrypted_hash]
            restored_sql = run(opening)
            self.assertEqual(sql, restored_sql)
            broken = private / "broken.cms"
            damaged = bytearray(encrypted.read_bytes())
            damaged[len(damaged) // 2] ^= 1
            broken.write_bytes(damaged)
            self.assertEqual(run([*opening[:-4], "--input", broken, "--sha256", sha(damaged)], ok=False), b"")
            self.assertEqual(run([*opening[:-1], "0" * 64], ok=False), b"")

            archive = io.BytesIO()
            with tarfile.open(fileobj=archive, mode="w") as tar:
                tar.add(source / "legacy/assets/public/settings/legacy-logo.png", arcname="settings/legacy-logo.png")
            assets = private / "assets.cms"
            run([*envelope, "seal", *common, "--output", assets], archive.getvalue())
            assets_plain = run([*envelope, "open", *common, "--key", key, "--synthetic", "--input", assets,
                                "--sha256", sha(assets.read_bytes())])
            with tarfile.open(fileobj=io.BytesIO(assets_plain)) as tar:
                self.assertEqual(tar.getnames(), ["settings/legacy-logo.png"])
                asset = tar.extractfile("settings/legacy-logo.png").read()
            self.assertEqual(sha(asset), sha((source / "legacy/assets/public/settings/legacy-logo.png").read_bytes()))
            file_tool = [sys.executable, HERE / "files.py"]
            unpacked = private / "unpacked"
            run([*file_tool, "unpack", "--destination", unpacked, "--max-files", "20", "--max-bytes", "100000"], assets_plain)
            self.assertEqual((unpacked / "settings/legacy-logo.png").read_bytes(), asset)
            bad_tar = io.BytesIO()
            with tarfile.open(fileobj=bad_tar, mode="w") as tar:
                entry = tarfile.TarInfo("../escape")
                entry.size = 1
                tar.addfile(entry, io.BytesIO(b"x"))
            run([*file_tool, "unpack", "--destination", private / "unsafe", "--max-files", "20",
                 "--max-bytes", "100000"], bad_tar.getvalue(), ok=False)

            clone = private / "clone.sqlite"
            with closing(sqlite3.connect(clone)) as db:
                db.executescript(restored_sql.decode())
                self.assertEqual(db.execute("PRAGMA integrity_check").fetchone()[0], "ok")
                self.assertEqual(db.execute("PRAGMA foreign_key_check").fetchall(), [])
            marker = private / ".presto-isolated"
            marker.write_text("synthetic-guard")
            keyfile = private / "hmac.key"
            keyfile.write_bytes(os.urandom(32))
            keyfile.chmod(0o600)
            snapshot = private / "files.json"
            run([*file_tool, "snapshot", "--root", unpacked, "--output", snapshot, "--key-file", keyfile])
            self.assertEqual(len(json.loads(snapshot.read_text())), 1)
            config = private / "connection.json"
            with closing(sqlite3.connect(clone)) as db:
                ran = {r[0] for r in db.execute("SELECT migration FROM migrations")}
            pending = sorted(p.stem for p in (PROJECT / "database/migrations").glob("*.php") if p.stem not in ran)
            config.write_text(json.dumps({"driver": "sqlite", "database": str(clone),
                "guard": "synthetic-guard", "key_file": str(keyfile), "network_isolated": True,
                "legacy_owner_id": 41, "tenant_public_id": "01J00000000000000000000001",
                "approved_pending_migrations": pending, "discard_setting_keys": ["labsmobile_api_key"]}))
            for file in (marker, keyfile, config):
                file.chmod(0o600)
            verify = ["php", HERE / "verify.php", config]
            baseline = private / "baseline.json"
            run([*verify, baseline])
            invalid_config = private / "invalid.json"
            invalid = json.loads(config.read_text())
            invalid["network_isolated"] = False
            invalid_config.write_text(json.dumps(invalid))
            invalid_config.chmod(0o600)
            run(["php", HERE / "clone-upgrade.php", invalid_config, "--apply-isolated"], ok=False)
            with closing(sqlite3.connect(clone)) as db:
                self.assertIsNone(db.execute("SELECT name FROM sqlite_master WHERE name='tenants'").fetchone())
            shutil.copytree(source / "legacy/assets/public", private / "restored-assets/storage/app/public")
            run(["php", HERE / "clone-upgrade.php", config, "--apply-isolated"])
            run(["php", HERE / "clone-upgrade.php", config, "--apply-isolated"])
            run(["php", HERE / "check-ownership.php", config])
            run([*verify, private / "migrated.json", baseline])
            with closing(sqlite3.connect(clone)) as db:
                self.assertEqual(db.execute("SELECT COUNT(*) FROM tenant_memberships WHERE user_id=41 AND role='owner'").fetchone()[0], 1)
                self.assertEqual(db.execute("SELECT COUNT(*) FROM users WHERE password IS NOT NULL OR caona_user_id IS NOT NULL").fetchone()[0], 0)
            with closing(sqlite3.connect(clone)) as db:
                db.execute("UPDATE loans SET balance_total = balance_total + 0.01 WHERE id = 102")
                db.commit()
            run([*verify, private / "discrepancy.json", baseline], ok=False)


if __name__ == "__main__":
    unittest.main()
