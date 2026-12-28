"""Run the existing PHPUnit suite only against memory SQLite or a disposable MariaDB."""

import argparse
import json
import os
from pathlib import Path
import re
import shutil
import subprocess
import tempfile
import time

from rehearse import MariaDB, PROJECT, SYNTHETIC_PASSWORD


def deprecation_locations(output):
    # Only the origin line of each deprecation, never messages or triggering stacks.
    return sorted(set(re.findall(r"(?m)^\d+\) [^\r\n]*?((?:app|tests|config|vendor)/[A-Za-z0-9_./-]+\.php:\d+)",
                                 output.replace('\\', '/'))))


def suite(engine, maria=None):
    with tempfile.TemporaryDirectory(prefix="presto-phase5-regression-") as tmp:
        env = os.environ.copy()
        env.update(APP_ENV="testing", APP_URL="http://localhost", APP_CONFIG_CACHE=str(Path(tmp) / "unused.php"),
                   APP_KEY="base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=", DB_URL="", DB_SOCKET="",
                   DB_CONNECTION="sqlite", DB_DATABASE=":memory:", CACHE_STORE="array", SESSION_DRIVER="array",
                   QUEUE_CONNECTION="sync", MAIL_MAILER="array", LABSMOBILE_ENABLED="false")
        config = "phpunit.xml"
        php = shutil.which("php") or "php"
        if maria:
            name = "presto_phase1_audit_test"
            maria.sql("CREATE TABLE presto_phase5_lab_guard (token VARCHAR(32) NOT NULL); "
                      f"INSERT INTO presto_phase5_lab_guard VALUES ('{maria.token}');", name)
            env.update(DB_CONNECTION="mysql", DB_HOST="127.0.0.1", DB_PORT=str(maria.port), DB_DATABASE=name,
                       DB_USERNAME="root", DB_PASSWORD=SYNTHETIC_PASSWORD, PRESTO_ISOLATED_MARIADB="1",
                       PRESTO_LAB_GUARD=maria.token, PRESTO_LAB_PORT=str(maria.port))
            probe = ('try {$p=new PDO("mysql:host=127.0.0.1;port=".getenv("DB_PORT").";dbname=".getenv("DB_DATABASE"),'
                     'getenv("DB_USERNAME"),getenv("DB_PASSWORD")); $v=$p->query("SELECT token FROM presto_phase5_lab_guard")->fetchColumn();'
                     'exit(hash_equals(getenv("PRESTO_LAB_GUARD"), (string)$v)?0:1);}catch(Throwable $e){exit(1);}')
            if subprocess.run([php, "-r", probe], env=env, capture_output=True).returncode:
                raise RuntimeError("Disposable MariaDB guard failed")
            config = "phpunit.mariadb.xml"
        started = time.perf_counter()
        result = subprocess.run([php, "vendor/bin/phpunit", "-c", config, "--bootstrap", "tools/migration/phpunit-guard.php", "--colors=never",
                                 "--display-deprecations", "--display-phpunit-deprecations"], cwd=PROJECT,
                                env=env, capture_output=True, timeout=1200, check=False)
        output = (result.stdout + result.stderr).decode("utf-8", errors="replace")
        summary = re.findall(r"(?:OK \([^\r\n]+\)|Tests: [^\r\n]+|Time: [^\r\n]+)", output)
        report = {"engine": engine, "exit_code": result.returncode, "seconds": round(time.perf_counter() - started, 3),
                  "summary": summary, "deprecation_locations": deprecation_locations(output),
                  "version": maria.version if maria else "SQLite in-memory"}
        if result.returncode:
            raise RuntimeError("PHPUnit failed; rerun the guarded suite for diagnostic details")
        return report


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--engine", choices=["sqlite", "mariadb", "both"], default="both")
    parser.add_argument("--report-dir", type=Path)
    args = parser.parse_args()
    for engine in (["sqlite", "mariadb"] if args.engine == "both" else [args.engine]):
        if engine == "mariadb":
            with MariaDB() as maria:
                result = suite(engine, maria)
        else:
            result = suite(engine)
        if args.report_dir:
            args.report_dir.mkdir(parents=True, exist_ok=True)
            (args.report_dir / f"phase-5-regression-{engine}.json").write_text(json.dumps(result, indent=2) + "\n", encoding="utf-8")
        print(json.dumps(result))


if __name__ == "__main__":
    main()
