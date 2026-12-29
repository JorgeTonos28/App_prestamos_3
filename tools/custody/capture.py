"""Explicitly authorized, read-only source capture. Requires a separately enforced writer barrier."""

import argparse
from datetime import datetime, timezone
import hashlib
import json
import os
from pathlib import Path
import re
import shlex
import subprocess
import sys

from envelope import checked_file, digest, private_parent, windows_private

HERE = Path(__file__).resolve().parent
SOURCE = "/home/solucionesbtp/caro.solucionesbtp.com"
OPTIONS = "/home/solucionesbtp/.caona-ops/presto-carolina-readonly.cnf"
SSH = ["ssh", "-T", "-o", "BatchMode=yes", "-o", "ConnectionAttempts=1", "-o", "ConnectTimeout=8",
       "-o", "StrictHostKeyChecking=yes", "-o", "ControlMaster=no", "-o", "ControlPersist=no",
       "-o", "ForwardAgent=no", "-o", "ClearAllForwardings=yes", "caona-prod"]


def utc(value):
    result = datetime.fromisoformat(value.replace("Z", "+00:00"))
    if result.tzinfo is None:
        raise ValueError("timezone required")
    return result.astimezone(timezone.utc)


def dump_version(output):
    # MariaDB clients have used both "Distrib" and "from" in --version output.
    match = re.search(r"\b(?:Distrib|from)\s+(\d+\.\d+\.\d+[-\w.+]*)", output)
    if not match:
        raise ValueError("unknown dump version")
    return match.group(1)


def require_window(end, seconds):
    # Leave five minutes for the operator to restore writers after an abort.
    if (utc(end) - datetime.now(timezone.utc)).total_seconds() < seconds + 300:
        raise ValueError("capture window too short")


def private_config(path):
    path = Path(path)
    if path.is_symlink() or not path.is_file():
        raise ValueError("invalid configuration")
    private_parent(path)
    if os.name == "posix" and (path.stat().st_uid != os.getuid() or path.stat().st_mode & 0o077):
        raise ValueError("private configuration required")
    windows_private(path)
    return json.loads(path.read_text(encoding="utf-8"))


def remote(command, data=None, timeout=45):
    result = subprocess.run([*SSH, command], input=data, stdout=subprocess.PIPE,
                            stderr=subprocess.DEVNULL, timeout=timeout)
    if result.returncode:
        raise ValueError("source preflight failed")
    return result.stdout


def inventory(expected):
    raw = remote(f"cd {SOURCE} && timeout 30s php", (HERE / "source-metadata.php").read_bytes())
    data = json.loads(raw)
    if data.get("database_identity_sha256") != expected or data.get("error"):
        raise ValueError("source identity mismatch")
    if any(v != "InnoDB" for v in (t["engine"] for t in data["tables"].values())):
        raise ValueError("nontransactional source")
    if any(v != 0 for v in data["visible_objects"].values()) or any(data["orphan_counts"].values()):
        raise ValueError("unsupported source objects or orphan references")
    if data["primary_key_tables"] != len(data["tables"]):
        raise ValueError("deterministic comparison requires primary keys")
    return data


def sealed_stream(command, output, config):
    encrypt = [sys.executable, str(HERE / "envelope.py"), "--openssl", config.get("openssl", "openssl"), "seal",
               "--certificate", config["certificate"], "--certificate-sha256", config["certificate_sha256"], "--output", str(output)]
    producer = subprocess.Popen([*SSH, command], stdout=subprocess.PIPE, stderr=subprocess.DEVNULL)
    consumer = None
    try:
        consumer = subprocess.Popen(encrypt, stdin=producer.stdout, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
        producer.stdout.close()
        consumer_status = consumer.wait(timeout=180)
        producer_status = producer.wait(timeout=10)
        if consumer_status or producer_status or not output.is_file() or not output.stat().st_size:
            raise ValueError("capture stream failed")
    finally:
        for process in (consumer, producer):
            if process and process.poll() is None:
                process.kill()
                process.wait()


def capture(config):
    now = datetime.now(timezone.utc)
    if (not config.get("approval_ref") or not config.get("barrier_receipt") or config.get("objects_visibility_verified") is not True
            or not utc(config["window_start_utc"]) <= now < utc(config["window_end_utc"])):
        raise ValueError("approval and active barrier required")
    end = config["window_end_utc"]
    require_window(end, 45)
    schema = config["source_schema"]
    if not re.fullmatch(r"[A-Za-z0-9_]+", schema):
        raise ValueError("invalid schema")
    assets = config["asset_roots"]
    if not assets or len(set(assets)) != len(assets) or any(a not in ("storage/app/public", "storage/app/private") for a in assets):
        raise ValueError("unapproved asset scope")
    root = Path(config["output_dir"])
    private_parent(root / "database.cms.partial")
    checked_file(config["certificate"], config["certificate_sha256"])
    if any((root / name).exists() for name in ("database.cms.partial", "assets.cms.partial", "database.cms", "assets.cms", "receipt.json")):
        raise ValueError("output already exists")
    # Verify the restricted dump client points at the same database as the application.
    sql = "SELECT SHA2(CONCAT_WS(CHAR(0),@@hostname,@@port,@@server_id,DATABASE()),256)"
    check = f"mariadb --defaults-file={OPTIONS} --batch --skip-column-names --database={schema} --execute={shlex.quote(sql)}"
    if remote(check).decode("ascii").strip() != config["source_identity_sha256"]:
        raise ValueError("dump client identity mismatch")
    require_window(end, 45)
    before = inventory(config["source_identity_sha256"])
    roots = " ".join(assets)  # Fixed allowlist above, never shell input.
    check_files = f"cd {SOURCE} && for p in {roots}; do test -d \"$p\" && test ! -L \"$p\" || exit 1; done; test -z \"$(find {roots} -type l -printf x -quit)\""
    remote(check_files)
    file_stats = remote(f"cd {SOURCE} && find {roots} -type f -printf '%s\\n' | awk '{{n++;s+=$1}} END {{printf \"%d %d\\n\",n,s}}'")
    file_count, file_bytes = map(int, file_stats.split())
    dump = (f"timeout --kill-after=3s 150s mariadb-dump --defaults-file={OPTIONS} --single-transaction --quick "
            f"--hex-blob --default-character-set=utf8mb4 --skip-lock-tables --skip-add-drop-table --skip-add-locks --skip-disable-keys --no-tablespaces "
            f"--tz-utc --skip-triggers {schema}")
    require_window(end, 190)
    sealed_stream(dump, root / "database.cms.partial", config)
    logical_options = (f"mariadb-dump --defaults-file={OPTIONS} --single-transaction --quick --hex-blob --default-character-set=utf8mb4 --tz-utc "
                       f"--no-tablespaces --skip-lock-tables --no-create-info --skip-triggers --order-by-primary "
                       f"--compact --skip-comments --skip-extended-insert --skip-add-locks --skip-disable-keys {schema}")
    require_window(end, 165)
    logical = remote("bash -o pipefail -c " + shlex.quote(f"timeout --kill-after=3s 150s {logical_options} | sha256sum"), timeout=165).decode("ascii").split()[0]
    if not re.fullmatch(r"[0-9a-f]{64}", logical):
        raise ValueError("logical digest unavailable")
    require_window(end, 45)
    version = remote("mariadb-dump --version").decode("ascii")
    version = dump_version(version)
    require_window(end, 190)
    sealed_stream(f"cd {SOURCE} && timeout --kill-after=3s 150s tar -cf - -- {roots}", root / "assets.cms.partial", config)
    require_window(end, 45)
    after = inventory(config["source_identity_sha256"])
    if (before["schema_sha256"], before["tables"], before["migrations"]) != (after["schema_sha256"], after["tables"], after["migrations"]):
        raise ValueError("source metadata changed during capture")
    require_window(end, 0)
    receipt = {"approval_ref": config["approval_ref"], "barrier_receipt": config["barrier_receipt"],
               "captured_utc": datetime.now(timezone.utc).isoformat(), "schema_sha256": before["schema_sha256"],
               "source_identity_sha256": config["source_identity_sha256"], "asset_roots": assets,
               "asset_files": file_count, "asset_bytes": file_bytes,
               "logical_sha256": logical, "dump_version": version,
               "tables": {k: v["rows"] for k, v in before["tables"].items()}}
    for name in ("database", "assets"):
        partial = root / (name + ".cms.partial")
        with partial.open("rb") as stream:
            receipt[name + "_sha256"] = digest(stream)
        os.link(partial, root / (name + ".cms"))  # Never overwrite an existing archive.
        partial.unlink()
    with (root / "receipt.json").open("x", encoding="utf-8") as out:
        json.dump(receipt, out, indent=2)
    if os.name == "posix":
        (root / "receipt.json").chmod(0o600)


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--config", required=True)
    parser.add_argument("--execute-authorized-capture", action="store_true")
    args = parser.parse_args()
    if not args.execute_authorized_capture:
        print("Capture not authorized for execution.", file=sys.stderr)
        return 1
    try:
        capture(private_config(args.config))
    except (OSError, ValueError, KeyError, subprocess.SubprocessError):
        print("Capture stopped; quarantine any partial encrypted outputs and inspect privately.", file=sys.stderr)
        return 1
    print("Authorized encrypted capture complete; verify the private receipt.")
    return 0


if __name__ == "__main__":
    sys.exit(main())
