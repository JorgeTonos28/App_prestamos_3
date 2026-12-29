"""Restore an authenticated capture into an explicitly isolated, empty MariaDB schema."""

import argparse
import hashlib
import json
from pathlib import Path
import re
import subprocess
import sys
import threading

from capture import HERE, private_config
from envelope import private_parent
from envelope import checked_file


def restore(config_path):
    config = private_config(config_path)
    if (config.get("driver") != "mysql" or config.get("network_isolated") is not True
            or config.get("host") != "127.0.0.1" or not re.fullmatch(r"presto_rehearsal_[a-z0-9_]+", config["database"])
            or not 1024 <= int(config["port"]) <= 65535 or config.get("username", "").lower() in ("", "root")
            or not config.get("current_user") or not config.get("server_hostname") or "server_id" not in config):
        raise ValueError("invalid target")
    root = Path(config_path).resolve().parent
    if not re.fullmatch(r"presto-rehearsal-[a-zA-Z0-9_-]+", root.name):
        raise ValueError("invalid root")
    capture = Path(config["capture_dir"]).resolve(strict=True)
    receipt_path = capture / "receipt.json"
    checked_file(receipt_path, config["receipt_sha256"])
    receipt = json.loads(receipt_path.read_text(encoding="utf-8"))
    if receipt["source_identity_sha256"] != config["source_identity_sha256"]:
        raise ValueError("source mismatch")
    options = Path(config["client_options"])
    if options.is_symlink() or not options.is_file():
        raise ValueError("invalid client options")
    import os
    if os.name == "posix" and (options.stat().st_uid != os.getuid() or options.stat().st_mode & 0o077):
        raise ValueError("private client options required")
    # The caller verifies restricted grants and the independent instance before execution.
    client = [config.get("mariadb", "mariadb"), "--defaults-file=" + str(options), "--protocol=TCP",
              "--host=127.0.0.1", "--port=" + str(config["port"]), "--database=" + config["database"],
              "--binary-mode", "--local-infile=0", "--batch", "--skip-column-names", "--raw"]

    def query(sql):
        result = subprocess.run([*client, "--execute=" + sql], stdout=subprocess.PIPE, stderr=subprocess.DEVNULL, timeout=30)
        if result.returncode:
            raise ValueError("database preflight failed")
        return result.stdout.decode("utf-8").strip()

    identity = query("SELECT CONCAT_WS(CHAR(9),DATABASE(),@@hostname,@@server_id,CURRENT_USER(),"
                     "(SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()))").split("\t")
    expected = [config["database"], config["server_hostname"], str(config["server_id"]), config["current_user"], "0"]
    if identity != expected:
        raise ValueError("target identity mismatch or schema not empty")
    opening = [sys.executable, str(HERE / "envelope.py"), "--openssl", config.get("openssl", "openssl"), "open",
               "--certificate", config["certificate"], "--certificate-sha256", config["certificate_sha256"],
               "--key", config["key"], "--key-pass-file", config["key_pass_file"]]

    def decrypt(name):
        return [*opening, "--input", str(capture / (name + ".cms")), "--sha256", receipt[name + "_sha256"]]

    producer = subprocess.Popen(decrypt("database"), stdout=subprocess.PIPE, stderr=subprocess.DEVNULL)
    consumer = None
    try:
        consumer = subprocess.Popen(client, stdin=producer.stdout, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
        producer.stdout.close()
        status = consumer.wait(timeout=600)
        if producer.wait(timeout=10) or status:
            raise ValueError("restore failed; isolate and discard this destination")
    finally:
        for process in (consumer, producer):
            if process and process.poll() is None:
                process.kill()
                process.wait()
    tables = receipt["tables"]
    if not tables or any(not re.fullmatch(r"[A-Za-z0-9_]+", name) for name in tables):
        raise ValueError("invalid table inventory")
    sql = " UNION ALL ".join(f"SELECT '{name}',COUNT(*) FROM `{name}`" for name in tables)
    counts = dict(line.split("\t") for line in query(sql).splitlines())
    if {name: int(value) for name, value in counts.items()} != tables:
        raise ValueError("restored counts differ")
    if query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()") != str(len(tables)):
        raise ValueError("unexpected restored objects")
    dump = config.get("mariadb_dump", "mariadb-dump")
    version = subprocess.run([dump, "--version"], stdout=subprocess.PIPE, stderr=subprocess.DEVNULL, timeout=15)
    match = re.search(rb"Distrib\s+([^\s,]+)", version.stdout)
    if version.returncode or not match or match.group(1).decode("ascii") != receipt["dump_version"]:
        raise ValueError("dump client versions differ")
    command = [dump, "--defaults-file=" + str(options), "--protocol=TCP", "--host=127.0.0.1",
               "--port=" + str(config["port"]), "--single-transaction", "--quick", "--hex-blob", "--default-character-set=utf8mb4", "--tz-utc",
               "--no-tablespaces", "--skip-lock-tables", "--no-create-info", "--skip-triggers", "--order-by-primary",
               "--compact", "--skip-comments", "--skip-extended-insert", "--skip-add-locks", "--skip-disable-keys",
               config["database"]]
    process = subprocess.Popen(command, stdout=subprocess.PIPE, stderr=subprocess.DEVNULL)
    hashed = []
    def read_digest():
        value = hashlib.sha256()
        for block in iter(lambda: process.stdout.read(1024 * 1024), b""):
            value.update(block)
        hashed.append(value.hexdigest())
    worker = threading.Thread(target=read_digest, daemon=True)
    worker.start()
    try:
        status = process.wait(timeout=180)
    finally:
        if process.poll() is None:
            process.kill()
            process.wait()
        worker.join(timeout=10)
        process.stdout.close()
    if status or hashed != [receipt["logical_sha256"]]:
        raise ValueError("logical content differs")
    destination = root / "restored-assets"
    private_parent(destination)
    unpack = [sys.executable, str(HERE / "files.py"), "unpack", "--destination", str(destination),
              "--max-files", str(config["max_archive_entries"]), "--max-bytes", str(config["max_archive_bytes"])]
    producer = subprocess.Popen(decrypt("assets"), stdout=subprocess.PIPE, stderr=subprocess.DEVNULL)
    consumer = None
    try:
        consumer = subprocess.Popen(unpack, stdin=producer.stdout, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
        producer.stdout.close()
        status = consumer.wait(timeout=600)
        if producer.wait(timeout=10) or status:
            raise ValueError("asset restoration failed")
    finally:
        for process in (consumer, producer):
            if process and process.poll() is None:
                process.kill()
                process.wait()
    manifest = root / "restored-files.json"
    inventory = subprocess.run([sys.executable, str(HERE / "files.py"), "snapshot", "--root", str(destination),
                                "--output", str(manifest), "--key-file", config["key_file"]],
                               stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL, timeout=600)
    if inventory.returncode:
        raise ValueError("asset inventory failed")
    records = json.loads(manifest.read_text(encoding="utf-8"))
    if len(records) != receipt["asset_files"] or sum(v["size"] for v in records.values()) != receipt["asset_bytes"]:
        raise ValueError("restored asset counts differ")


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--config", required=True)
    parser.add_argument("--execute-isolated-restore", action="store_true")
    args = parser.parse_args()
    if not args.execute_isolated_restore:
        print("Restore not authorized for execution.", file=sys.stderr)
        return 1
    try:
        restore(args.config)
    except (OSError, ValueError, KeyError, subprocess.SubprocessError):
        print("Restore stopped; quarantine the isolated destination and inspect privately.", file=sys.stderr)
        return 1
    print("Isolated restore, table counts and file counts verified.")
    return 0


if __name__ == "__main__":
    sys.exit(main())
