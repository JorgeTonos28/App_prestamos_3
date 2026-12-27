import os
import hashlib
import json
from pathlib import Path
import shutil
import sqlite3
import subprocess
import tempfile
import unittest
import zipfile
from contextlib import closing

from rehearse import check_sqlite, compare, digest, restore_assets, sqlite_dump, sqlite_restore


class RehearsalSafetyTest(unittest.TestCase):
    def test_logical_restore_and_nonempty_target(self):
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            with closing(sqlite3.connect(root / "legacy.sqlite")) as db, db:
                db.execute("CREATE TABLE sample (id INTEGER PRIMARY KEY, amount NUMERIC)")
                db.execute("INSERT INTO sample VALUES (1, 12.34)")
            (root / "trial_a.sqlite").touch()
            backup = root / "backup.sql"
            sqlite_dump(root, backup)
            before = digest(backup)
            sqlite_restore(root, backup, "trial_a")
            check_sqlite(root / "trial_a.sqlite")
            self.assertEqual(before, digest(backup))
            with self.assertRaisesRegex(RuntimeError, "not empty"):
                sqlite_restore(root, backup, "trial_a")

    def test_archive_rejects_unexpected_paths(self):
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            archive = root / "assets.zip"
            with zipfile.ZipFile(archive, "w") as data:
                data.writestr("../escape", b"synthetic")
            with self.assertRaisesRegex(RuntimeError, "Unexpected"):
                restore_assets(archive, root / "target")
            self.assertFalse((root / "escape").exists())

    def test_reconciliation_rejects_differences(self):
        with self.assertRaisesRegex(RuntimeError, "loans"):
            compare({"tables": {"loans": {"count": 1}}}, {"tables": {"loans": {"count": 2}}}, "trial")

    def test_reconciliation_detects_lost_duplicated_and_changed_rows(self):
        with closing(sqlite3.connect(":memory:")) as db:
            db.execute("CREATE TABLE loans (id INTEGER PRIMARY KEY, balance TEXT NOT NULL)")
            db.executemany("INSERT INTO loans VALUES (?, ?)", [(1, "12.34"), (2, "56.78")])

            def snapshot():
                rows = db.execute("SELECT id, balance FROM loans ORDER BY id").fetchall()
                encoded = json.dumps(rows, separators=(",", ":")).encode()
                return {"tables": {"loans": {"count": len(rows), "sha256": hashlib.sha256(encoded).hexdigest()}}}

            original = snapshot()
            for statement in ("DELETE FROM loans WHERE id = 1", "INSERT INTO loans VALUES (3, '12.34')",
                              "UPDATE loans SET balance = '12.35' WHERE id = 1"):
                db.execute("SAVEPOINT mutation")
                db.execute(statement)
                with self.assertRaisesRegex(RuntimeError, "loans"):
                    compare(original, snapshot(), "mutated copy")
                db.execute("ROLLBACK TO mutation")
                db.execute("RELEASE mutation")

    @unittest.skipUnless(shutil.which("php"), "PHP is unavailable")
    def test_php_entry_point_rejects_missing_lab_authorization(self):
        env = os.environ.copy()
        env.pop("PRESTO_MIGRATION_LAB", None)
        script = Path(__file__).with_name("lab.php")
        result = subprocess.run(["php", str(script), "seed"], env=env, capture_output=True)
        self.assertNotEqual(result.returncode, 0)
        self.assertIn(b"LAB_environment", result.stderr)


if __name__ == "__main__":
    unittest.main()
