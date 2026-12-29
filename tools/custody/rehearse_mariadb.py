"""Exercise custody tools on a disposable, labelled MariaDB 11.4 container only."""

import hashlib
from datetime import datetime, timedelta, timezone
import json
import os
from pathlib import Path
import re
import secrets
import shlex
import shutil
import subprocess
import sys
import tempfile
import time
import traceback
from unittest.mock import patch

HERE = Path(__file__).resolve().parent
PROJECT = HERE.parents[1]
sys.path.insert(0, str(PROJECT))
sys.path.insert(0, str(HERE))
from tools.migration.rehearse import MariaDB, lab, run  # Guarded synthetic lab only.
import capture
import restore

phase = "startup"


def sha(data):
    return hashlib.sha256(data).hexdigest()


def require(condition, code):
    if not condition:
        raise RuntimeError(code)


def private(path, content):
    path.write_bytes(content if isinstance(content, bytes) else content.encode())
    path.chmod(0o600)


def exercise(maria, root, lab_root):
    global phase
    phase = "seed"
    (lab_root / ".presto-lab").write_text("presto-synthetic-only")
    (lab_root / ".presto-mariadb-guard").write_text(maria.token)
    lab(lab_root, "legacy", "mysql", maria.port, "seed")
    maria.sql("DROP TABLE presto_phase5_lab_guard;", "presto_p5_legacy")
    schema = "presto_rehearsal_custody"
    password = secrets.token_urlsafe(32)
    maria.sql(f"CREATE DATABASE `{schema}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci; "
              f"CREATE USER 'presto_custody'@'%' IDENTIFIED BY '{password}'; "
              f"GRANT ALL PRIVILEGES ON `{schema}`.* TO 'presto_custody'@'%';")
    host, server_id = maria.sql("SELECT @@hostname, @@server_id;").decode().strip().split("\t")
    names = maria.sql("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA='presto_p5_legacy' "
                      "AND TABLE_TYPE='BASE TABLE' ORDER BY TABLE_NAME;").decode().splitlines()
    require(bool(names) and all(re.fullmatch(r"[a-z_]+", name) for name in names), "source_tables")
    counts = {name: int(maria.sql(f"SELECT COUNT(*) FROM `{name}`;", "presto_p5_legacy").decode().strip()) for name in names}
    source_hash = maria.sql("SELECT SHA2(CONCAT_WS(CHAR(0),@@hostname,@@port,@@server_id,DATABASE()),256);", "presto_p5_legacy").decode().strip()
    ran = set(maria.sql("SELECT migration FROM migrations;", "presto_p5_legacy").decode().splitlines())
    pending = sorted(p.stem for p in (PROJECT / "database/migrations").glob("*.php") if p.stem not in ran)

    options = root / "client.cnf"
    client_data = f"[client]\nuser=presto_custody\npassword={password}\n"
    private(options, client_data)
    run(["docker", "exec", "-i", maria.name, "sh", "-c", "umask 077; cat > /tmp/presto-custody-client.cnf"],
        input_bytes=client_data.encode())
    # The production restore invokes normal client binaries. These wrappers run the same
    # pinned container's clients and translate only the synthetic loopback port/options path.
    wrapper = '''#!/usr/bin/env python3
import os, sys
binary = "mariadb-dump" if "dump" in os.path.basename(sys.argv[0]) else "mariadb"
args = ["--defaults-file=/tmp/presto-custody-client.cnf" if x.startswith("--defaults-file=") else
        "--port=3306" if x.startswith("--port=") else x for x in sys.argv[1:]]
os.execvp("docker", ["docker", "exec", "-i", os.environ["PRESTO_CUSTODY_CONTAINER"], binary, *args])
'''
    client, dump_client = root / "client-wrapper", root / "dump-wrapper"
    for path in (client, dump_client):
        path.write_text(wrapper)
        path.chmod(0o700)
    cert, key, encrypted, passfile, hmac_key = (root / x for x in ("cert.pem", "key.pem", "protected.pem", "pass", "hmac.key"))
    run(["openssl", "req", "-x509", "-newkey", "rsa:3072", "-keyout", key, "-out", cert,
         "-noenc", "-days", "1", "-subj", "/CN=Presto-synthetic"])
    private(passfile, "synthetic-only\n")
    private(hmac_key, os.urandom(32))
    run(["openssl", "pkey", "-in", key, "-aes-256-cbc", "-passout", "file:" + str(passfile), "-out", encrypted])
    key.unlink()
    capture_dir = root / "capture"
    capture_dir.mkdir(mode=0o700)
    synthetic_source = root / "synthetic-source"
    logo = synthetic_source / "storage/app/public/settings/legacy-logo.png"
    logo.parent.mkdir(parents=True)
    shutil.copyfile(lab_root / "legacy/assets/public/settings/legacy-logo.png", logo)
    source_command = ('export MYSQL_PWD="$MARIADB_ROOT_PASSWORD"; exec mariadb-dump --user=root '
                      '--single-transaction --quick --hex-blob --default-character-set=utf8mb4 --skip-lock-tables '
                      '--skip-add-drop-table --skip-add-locks --skip-disable-keys --no-tablespaces --tz-utc '
                      '--skip-triggers presto_p5_legacy')
    logical_command = ('export MYSQL_PWD="$MARIADB_ROOT_PASSWORD"; exec mariadb-dump --user=root '
                       '--single-transaction --quick --hex-blob --default-character-set=utf8mb4 --tz-utc '
                       '--no-tablespaces --skip-lock-tables --no-create-info --skip-triggers --order-by-primary '
                       '--compact --skip-comments --skip-extended-insert --skip-add-locks --skip-disable-keys presto_p5_legacy')
    docker = ["docker", "exec", "-i", maria.name, "sh", "-c"]
    version = run(["docker", "exec", maria.name, "mariadb-dump", "--version"]).decode()
    # Substitute only the SSH transport and source metadata probe. The actual
    # capture orchestrator, dump, encryption, receipt and restore run unchanged.
    def source_remote(command, **_):
        if command.startswith("mariadb --defaults-file="):
            return (source_hash + "\n").encode()
        if command.startswith("bash -o pipefail"):
            return (sha(run([*docker, logical_command])) + "  -\n").encode()
        if command == "mariadb-dump --version":
            return version.encode()
        if " | awk " in command:
            return f"1 {logo.stat().st_size}\n".encode()
        if "test ! -L" in command and "find " in command:
            return b""
        raise RuntimeError("unexpected_synthetic_source_command")

    metadata = {"schema_sha256": sha(json.dumps(names).encode()),
                "tables": {name: {"rows": count, "engine": "InnoDB"} for name, count in counts.items()},
                "migrations": sorted(ran)}
    sealed_stream = capture.sealed_stream
    def source_stream(command, output, config):
        if "mariadb-dump --defaults-file=" in command:
            transport, translated = docker, source_command
        elif "tar -cf -" in command:
            transport = ["sh", "-c"]
            translated = "tar -cf - -C " + shlex.quote(str(synthetic_source)) + " storage/app/public"
        else:
            raise RuntimeError("unexpected_synthetic_stream")
        with patch.object(capture, "SSH", transport):
            sealed_stream(translated, output, config)

    now = datetime.now(timezone.utc)
    capture_config = {"approval_ref": "synthetic-test", "barrier_receipt": "synthetic-test",
                      "window_start_utc": (now - timedelta(minutes=1)).isoformat(),
                      "window_end_utc": (now + timedelta(minutes=30)).isoformat(),
                      "objects_visibility_verified": True, "source_schema": "presto_p5_legacy",
                      "source_identity_sha256": source_hash, "asset_roots": ["storage/app/public"],
                      "output_dir": str(capture_dir), "certificate": str(cert),
                      "certificate_sha256": sha(cert.read_bytes())}
    phase = "encrypted_capture"
    with patch.object(capture, "remote", side_effect=source_remote), \
            patch.object(capture, "inventory", return_value=metadata), \
            patch.object(capture, "sealed_stream", side_effect=source_stream):
        capture.capture(capture_config)
    original_receipt = (capture_dir / "receipt.json").read_bytes()
    receipt = json.loads(original_receipt)
    guard = secrets.token_hex(24)
    private(root / ".presto-isolated", guard)
    config = {"driver": "mysql", "host": "127.0.0.1", "port": maria.port, "database": schema,
              "username": "presto_custody", "password": password, "server_hostname": host, "server_id": server_id,
              "current_user": "presto_custody@%", "client_options": str(options), "guard": guard,
              "key_file": str(hmac_key), "network_isolated": True, "legacy_owner_id": 41,
              "tenant_public_id": "01J00000000000000000000001", "approved_pending_migrations": pending,
              "discard_setting_keys": ["labsmobile_api_key"], "capture_dir": str(capture_dir),
              "receipt_sha256": sha((capture_dir / "receipt.json").read_bytes()), "source_identity_sha256": source_hash,
              "certificate": str(cert), "certificate_sha256": sha(cert.read_bytes()), "key": str(encrypted),
              "key_pass_file": str(passfile), "max_archive_entries": 100, "max_archive_bytes": 1000000,
              "mariadb": str(client), "mariadb_dump": str(dump_client)}
    config_file = root / "clone.json"
    private(config_file, json.dumps(config))
    os.environ["PRESTO_CUSTODY_CONTAINER"] = maria.name
    phase = "tamper_rejection"
    # A modified authenticated envelope must fail before an import can succeed.
    original = (capture_dir / "database.cms").read_bytes()
    damaged = bytearray(original); damaged[len(damaged) // 2] ^= 1
    (capture_dir / "database.cms").write_bytes(damaged)
    bad = dict(receipt, database_sha256=sha(damaged))
    private(capture_dir / "receipt.json", json.dumps(bad))
    bad_config = dict(config, receipt_sha256=sha((capture_dir / "receipt.json").read_bytes()))
    bad_file = root / "bad.json"; private(bad_file, json.dumps(bad_config))
    try:
        restore.restore(bad_file)
        raise RuntimeError("tamper_accepted")
    except ValueError:
        pass
    (capture_dir / "database.cms").write_bytes(original)
    private(capture_dir / "receipt.json", original_receipt)
    phase = "restore_and_reject_nonempty"
    restore.restore(config_file)
    try:
        restore.restore(config_file)
        raise RuntimeError("nonempty_restore_accepted")
    except ValueError:
        pass
    phase = "baseline"
    verify = ["php", str(HERE / "verify.php"), str(config_file)]
    baseline = root / "baseline.json"
    run([*verify, str(baseline)])
    invalid = dict(config, network_isolated=False)
    private(bad_file, json.dumps(invalid))
    result = subprocess.run(["php", str(HERE / "clone-upgrade.php"), str(bad_file), "--apply-isolated"],
                            stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
    require(result.returncode != 0, "unsafe_upgrade_accepted")
    phase = "migration_and_replay"
    upgrade = ["php", str(HERE / "clone-upgrade.php"), str(config_file), "--apply-isolated"]
    run(upgrade); run(upgrade)
    phase = "reconciliation_and_ownership"
    run([*verify, str(root / "migrated.json"), str(baseline)])
    run(["php", str(HERE / "check-ownership.php"), str(config_file)])
    # Tenant IDs are generated by the isolated database. Locate only this synthetic asset.
    matches = list((root / "restored-assets/storage/app/private/tenants").glob("*/settings/legacy-logo.png"))
    require(len(matches) == 1 and sha(matches[0].read_bytes()) == sha((lab_root / "legacy/assets/public/settings/legacy-logo.png").read_bytes()), "asset_hash")
    phase = "cent_discrepancy"
    run([str(client), "--defaults-file=" + str(options), "--protocol=TCP", "--host=127.0.0.1",
         "--port=" + str(maria.port), "--database=" + schema, "--execute=UPDATE loans SET balance_total=balance_total+0.01 WHERE id=102"])
    result = subprocess.run([*verify, str(root / "discrepancy.json"), str(baseline)], stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
    require(result.returncode != 0, "cent_discrepancy_accepted")


def main():
    if os.environ.get("PRESTO_CUSTODY_MARIADB") != "1" or not os.environ.get("PRESTO_LAB_MARIADB_IMAGE", "").startswith("mariadb@sha256:"):
        print("Explicit synthetic run and a pinned MariaDB image are required.", file=sys.stderr)
        return 1
    started = time.monotonic()
    try:
        with tempfile.TemporaryDirectory(prefix="presto-rehearsal-synthetic-") as tmp, \
                tempfile.TemporaryDirectory(prefix="presto-phase5-") as lab_dir, MariaDB() as maria:
            exercise(maria, Path(tmp).resolve(), Path(lab_dir).resolve())
            version = maria.version
        print(json.dumps({"engine": version, "synthetic": True, "capture_stream": True, "authenticated_restore": True,
                          "tamper_rejected": True, "migration_replayed": True, "exact_reconciliation": True,
                          "ownership_and_assets": True, "cent_discrepancy_rejected": True,
                          "temporary_resources_removed": True, "seconds": round(time.monotonic() - started, 2)}))
    except Exception as error:
        frames = traceback.extract_tb(error.__traceback__)
        location = f"{Path(frames[-1].filename).name}:{frames[-1].lineno}" if frames else "unknown"
        print(f"Synthetic MariaDB exercise failed: {phase}, {type(error).__name__} at {location}", file=sys.stderr)
        return 1
    return 0


if __name__ == "__main__":
    sys.exit(main())
