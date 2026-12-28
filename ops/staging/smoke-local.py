"""Run a disposable, network-isolated Compose smoke test on the local Docker engine."""

import argparse
import base64
import json
import os
from pathlib import Path
import re
import secrets
import subprocess
import sys
import tempfile
import time
import uuid

from preflight import require, verify_images

HERE = Path(__file__).resolve().parent


def execute(args, check=True, input=None):
    allowed = ("PATH", "HOME", "USERPROFILE", "SYSTEMROOT", "WINDIR", "TEMP", "TMP", "DOCKER_CONFIG", "XDG_RUNTIME_DIR")
    environment = {key: os.environ[key] for key in allowed if key in os.environ}
    return subprocess.run(args, input=input, capture_output=True, text=True, check=check, timeout=600, env=environment)


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    for kind in ("core", "presto"):
        parser.add_argument(f"--{kind}-image", required=True)
        parser.add_argument(f"--{kind}-sha", required=True)
    args = parser.parse_args()
    require(not os.environ.get("DOCKER_HOST") and not os.environ.get("DOCKER_CONTEXT"), "Remote Docker overrides forbidden")
    endpoint = execute(["docker", "context", "inspect", "--format", "{{.Endpoints.docker.Host}}"]).stdout.strip()
    require(endpoint.startswith(("unix://", "npipe://")), "Local Docker engine required")
    compose = {}
    for kind in ("core", "presto"):
        image, sha = getattr(args, kind + "_image"), getattr(args, kind + "_sha")
        require(re.fullmatch(r"sha256:[0-9a-f]{64}", image) and re.fullmatch(r"[0-9a-f]{40}", sha), "Exact image IDs and SHAs required")
        compose[kind.upper() + "_IMAGE"] = image
        compose[kind.upper() + "_SOURCE_SHA"] = sha
    verify_images(compose)
    project = "caona-presto-staging-lab-" + uuid.uuid4().hex
    label = "label=com.docker.compose.project=" + project
    for command in (["docker", "ps", "-aq"], ["docker", "volume", "ls", "-q"], ["docker", "network", "ls", "-q"]):
        require(not execute(command + ["--filter", label]).stdout.strip(), "Project already exists")
    with tempfile.TemporaryDirectory(prefix="presto-compose-lab-") as temp:
        root = Path(temp)
        if os.name != "nt":
            root.chmod(0o700)

        def write(name, value):
            path = root / name
            path.write_text(value, encoding="utf-8")
            if os.name != "nt":
                path.chmod(0o600)

        def example(kind):
            return dict(line.split("=", 1) for line in (HERE / "examples" / (kind + ".env.example")).read_text().splitlines() if "=" in line)

        def envfile(name, values):
            write(name + ".env", "\n".join(f"{k}={v}" for k, v in values.items()) + "\n")

        compose.update(STAGING_PROJECT=project, STAGING_CONFIG_DIR=str(root), ACME_EMAIL="lab@example.test", STAGING_ALLOWED_CIDRS="127.0.0.1/32")
        envfile("compose", compose)
        for kind in ("core", "presto"):
            values = example(kind)
            password = secrets.token_urlsafe(48)
            write(kind + "-db-password", password)
            write(kind + "-db-root", secrets.token_urlsafe(48))
            values.update(APP_KEY="base64:" + base64.b64encode(secrets.token_bytes(32)).decode(), DB_PASSWORD=password,
                          BILLING_SANDBOX_ENABLED="false", PRESTO_CAONA_ENABLED="false", PRESTO_COMMERCIAL_ENABLED="false")
            envfile(kind, values)
        override = root / "isolated.yml"
        write("isolated.yml", "networks:\n  core-egress: {internal: true}\n  presto-egress: {internal: true}\n  proxy-egress: {internal: true}\n")
        dc = ["docker", "compose", "--env-file", str(root / "compose.env"), "-f", str(HERE / "compose.yml"), "-f", str(override)]
        stage = "configuration"
        try:
            execute(dc + ["config", "--quiet"])
            stage = "databases"
            execute(dc + ["up", "-d", "--wait", "core-db", "presto-db"])
            for kind in ("core", "presto"):
                stage = kind + " migrations"
                execute(dc + ["run", "--rm", "--no-deps", "--user", "www-data", kind + "-web", "php", "artisan", "migrate", "--force"])
            stage = "synthetic enrollment"
            run_presto = dc + ["run", "--rm", "--no-deps", "--user", "www-data", "-T",
                               "-e", "PRESTO_CAONA_ENABLED=true", "-e", "PRESTO_COMMERCIAL_ENABLED=true", "presto-web", "php"]
            fixture = ("require 'vendor/autoload.php'; $app=require 'bootstrap/app.php'; "
                       "$app->make(Illuminate\\Contracts\\Console\\Kernel::class)->bootstrap(); "
                       "App\\Models\\User::forceCreate(['name'=>'Synthetic Owner','email'=>'presto.owner.staging@example.test',"
                       "'password'=>null,'email_verified_at'=>now(),'identity_linked_at'=>now(),"
                       "'caona_user_id'=>(string) Illuminate\\Support\\Str::ulid()]);")
            execute(run_presto + ["-r", fixture])
            seed = (HERE / "seed-synthetic.php").read_text(encoding="utf-8")
            command = run_presto + ["-f", "/dev/stdin", "--"]
            require(execute(command + ["--apply", "--confirm=wrong"], check=False, input=seed).returncode != 0,
                    "Invalid confirmation was accepted")
            require("Tenants to create: 2" in execute(command, input=seed).stdout, "Dry run failed")
            for count in (2, 0):
                result = execute(command + ["--apply", "--confirm=PRESTO_STAGING_SYNTHETIC"], input=seed)
                require(f"Created: {count}" in result.stdout, "Synthetic setup is not idempotent")
            stage = "services"
            services = [kind + "-" + service for kind in ("core", "presto") for service in ("web", "worker", "scheduler")]
            execute(dc + ["up", "-d", "--wait"] + services)
            stage = "health"
            for kind in ("core", "presto"):
                execute(dc + ["exec", "-T", kind + "-web", "php", "-r", "exit(@file_get_contents('http://127.0.0.1/up') === false ? 1 : 0);"])
                execute(dc + ["exec", "-T", kind + "-scheduler", "php", "artisan", "schedule:list", "--no-ansi"])
            stage = "restart"
            execute(dc + ["restart", "core-worker", "presto-worker"])
            time.sleep(3)
            running = execute(dc + ["ps", "--status", "running", "--services"]).stdout.splitlines()
            require(set(services + ["core-db", "presto-db"]).issubset(running), "A service stopped")
            for service in services:
                container = execute(dc + ["ps", "-q", service]).stdout.strip()
                state = execute(["docker", "inspect", "--format", "{{.State.Running}} {{.State.Restarting}}", container]).stdout.strip()
                require(state == "true false", "A service is restarting")
        except (OSError, ValueError, subprocess.SubprocessError):
            print("Isolated Compose smoke failed at " + stage + ". Inspect the test configuration locally without publishing secrets.", file=sys.stderr)
            return 1
        finally:
            # The random project was verified absent before creation. No other project's volumes are touched.
            cleanup = execute(dc + ["--profile", "runtime", "down", "--volumes", "--remove-orphans"], check=False)
            remaining = any(execute(command + ["--filter", label]).stdout.strip() for command in
                            (["docker", "ps", "-aq"], ["docker", "volume", "ls", "-q"], ["docker", "network", "ls", "-q"]))
            if cleanup.returncode or remaining:
                print("Isolated project cleanup failed. Review project " + project + ".", file=sys.stderr)
                raise SystemExit(1)
    print(json.dumps({"result": "passed", "databases": 2, "web": 2, "workers": 2, "schedulers": 2,
                      "synthetic_enrollment_idempotent": True, "cleanup_verified": True, "external_network": False}))
    return 0


if __name__ == "__main__":
    try:
        sys.exit(main())
    except (ValueError, OSError, KeyError, subprocess.SubprocessError):
        sys.exit("Isolated Compose smoke preflight failed.")
