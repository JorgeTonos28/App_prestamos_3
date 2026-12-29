"""Exercise the protected envelope and verifier with disposable synthetic fixtures only."""

import hashlib
from contextlib import closing
import io
import json
import os
from pathlib import Path
import shutil
import sqlite3
import subprocess
import sys
import tarfile
import tempfile
import unittest

PROJECT = Path(__file__).resolve().parents[2]
sys.path.insert(0, str(PROJECT))
from tools.migration.rehearse import lab  # Synthetic fixture and guarded lab only.

HERE = Path(__file__).resolve().parent
OPENSSL = os.environ.get("PRESTO_TEST_OPENSSL", "openssl")


def run(args, data=None, ok=True):
    result = subprocess.run([str(x) for x in args], input=data, stdout=subprocess.PIPE,
                            stderr=subprocess.PIPE, cwd=PROJECT, timeout=120)
    if (result.returncode == 0) != ok:
        raise AssertionError(f"{Path(args[0]).name}: unexpected exit {result.returncode}; "
                             f"{result.stderr.decode(errors='replace')[:200]}")
    return result.stdout


def sha(data):
    return hashlib.sha256(data).hexdigest()


class ProtectedRehearsal(unittest.TestCase):
    def test_encrypted_restore_migration_and_discrepancy(self):
        with tempfile.TemporaryDirectory(prefix="presto-phase5-") as lab_dir, \
                tempfile.TemporaryDirectory(prefix="presto-rehearsal-synthetic-") as private_dir:
            source, private = Path(lab_dir), Path(private_dir)
            (source / ".presto-lab").write_text("presto-synthetic-only")
            (source / "legacy.sqlite").touch()
            lab(source, "legacy", "sqlite", None, "seed")
            cert, key = private / "cert.pem", private / "key.pem"
            run([OPENSSL, "req", "-x509", "-newkey", "rsa:3072", "-keyout", key,
                 "-out", cert, "-noenc", "-days", "1", "-subj", "/CN=Presto-synthetic"])
            cert_hash = sha(cert.read_bytes())
            common = ["--certificate", cert, "--certificate-sha256", cert_hash]
            envelope = [sys.executable, HERE / "envelope.py", "--openssl", OPENSSL]

            with closing(sqlite3.connect(source / "legacy.sqlite")) as db:
                sql = "\n".join(db.iterdump()).encode()
            encrypted = private / "database.cms"
            run([*envelope, "seal", *common, "--output", encrypted], sql)
            self.assertNotIn(b"Synthetic owner", encrypted.read_bytes())
            encrypted_hash = sha(encrypted.read_bytes())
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

            clone = private / "clone.sqlite"
            with closing(sqlite3.connect(clone)) as db:
                db.executescript(restored_sql.decode())
                self.assertEqual(db.execute("PRAGMA integrity_check").fetchone()[0], "ok")
                self.assertEqual(db.execute("PRAGMA foreign_key_check").fetchall(), [])
            marker = private / ".presto-isolated"
            marker.write_text("synthetic-guard")
            keyfile = private / "hmac.key"
            keyfile.write_bytes(os.urandom(32))
            config = private / "connection.json"
            config.write_text(json.dumps({"driver": "sqlite", "database": str(clone),
                                          "guard": "synthetic-guard", "key_file": str(keyfile)}))
            for file in (marker, keyfile, config):
                file.chmod(0o600)
            verify = ["php", HERE / "verify.php", config]
            baseline = private / "baseline.json"
            run([*verify, baseline])
            # The guarded Phase 5 lab is used exclusively on the synthetic copy.
            shutil.copyfile(clone, source / "trial_a.sqlite")
            shutil.copytree(source / "legacy/assets", source / "trial_a/assets")
            lab(source, "trial_a", "sqlite", None, "upgrade")
            shutil.copyfile(source / "trial_a.sqlite", clone)
            run([*verify, private / "migrated.json", baseline])
            with closing(sqlite3.connect(clone)) as db:
                db.execute("UPDATE loans SET balance_total = balance_total + 0.01 WHERE id = 102")
                db.commit()
            run([*verify, private / "discrepancy.json", baseline], ok=False)


if __name__ == "__main__":
    unittest.main()
