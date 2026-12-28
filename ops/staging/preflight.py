"""Validate private staging configuration without printing values or contacting services."""

import argparse
import base64
import ipaddress
import json
import os
from pathlib import Path
import re
import stat
import subprocess
import sys

CORE = "https://core-staging.caonalabs.com"
PRESTO = "https://presto-staging.caonalabs.com"


def read_private(path):
    if path.is_symlink() or not path.is_file():
        raise ValueError("Missing or linked configuration file")
    if os.name != "nt" and stat.S_IMODE(path.stat().st_mode) & 0o077:
        raise ValueError("Configuration must be accessible only to its owner")
    return path.read_text(encoding="utf-8").strip()


def dotenv(path):
    result = {}
    for line in read_private(path).splitlines():
        if not line.strip() or line.lstrip().startswith("#"):
            continue
        key, sep, value = line.partition("=")
        if not sep or not re.fullmatch(r"[A-Z][A-Z0-9_]*", key) or key in result:
            raise ValueError("Invalid or duplicate configuration key")
        if len(value) >= 2 and value[0] == value[-1] and value[0] in "\"'":
            value = value[1:-1]
        result[key] = value
    return result


def require(condition, message):
    if not condition:
        raise ValueError(message)


def verify_images(compose, inspect=None):
    if inspect is None:
        def inspect(reference):
            template = '{"id":{{json .Id}},"labels":{{json .Config.Labels}}}'
            result = subprocess.run(["docker", "image", "inspect", "--format", template, reference],
                                    check=True, capture_output=True, text=True, timeout=30)
            return json.loads(result.stdout)

    for kind in ("core", "presto"):
        reference = compose[kind.upper() + "_IMAGE"]
        image = inspect(reference)
        labels = image.get("labels") or {}
        require(labels.get("com.caona.app") == kind and labels.get("org.opencontainers.image.revision")
                == compose[kind.upper() + "_SOURCE_SHA"], "Image provenance mismatch")
        if reference.startswith("sha256:"):
            require(image.get("id") == reference, "Image content ID mismatch")


def validate(directory, bootstrap=False):
    require(not directory.is_symlink(), "Linked configuration directory is forbidden")
    directory = directory.resolve()
    if os.name != "nt":
        require(not stat.S_IMODE(directory.stat().st_mode) & 0o077, "Private directory permissions required")
    compose, core, presto = (dotenv(directory / name) for name in ("compose.env", "core.env", "presto.env"))
    require(Path(compose.get("STAGING_CONFIG_DIR", "")).resolve() == directory, "Configuration directory mismatch")
    require(re.fullmatch(r"caona-presto-staging(?:-[a-z0-9-]+)?", compose.get("STAGING_PROJECT", "")), "Invalid project name")
    for key in ("CORE_IMAGE", "PRESTO_IMAGE"):
        require(re.fullmatch(r"(?:[a-z0-9./:_-]+@)?sha256:[0-9a-f]{64}", compose.get(key, "")), "Immutable image digest required")
    for key in ("CORE_SOURCE_SHA", "PRESTO_SOURCE_SHA"):
        require(re.fullmatch(r"[0-9a-f]{40}", compose.get(key, "")), "Exact source revision required")
    require(re.fullmatch(r"[^@\s]+@[^@\s]+", compose.get("ACME_EMAIL", "")), "Certificate contact required")
    try:
        networks = [ipaddress.ip_network(x, strict=False) for x in compose.get("STAGING_ALLOWED_CIDRS", "").split()]
    except ValueError:
        networks = []
    require(networks and all(n.prefixlen > 0 for n in networks), "Restricted operator CIDRs required")
    for app, url, dbhost, dbname in ((core, CORE, "core-db", "caona_core_staging"),
                                    (presto, PRESTO, "presto-db", "presto_staging")):
        require(app.get("APP_ENV") == "staging" and app.get("APP_URL") == url, "Invalid staging origin")
        require(app.get("DB_CONNECTION") == "mysql" and app.get("DB_HOST") == dbhost
                and app.get("DB_PORT") == "3306" and app.get("DB_DATABASE") == dbname and app.get("DB_USERNAME") == dbname,
                "Invalid isolated database configuration")
        require(app.get("SESSION_DRIVER") == "database" and app.get("CACHE_STORE") == "database"
                and app.get("QUEUE_CONNECTION") == "database", "Persistent isolated services required")
        require(not app.get("DB_URL") and not app.get("DB_SOCKET"), "Database overrides are forbidden")
        key = app.get("APP_KEY", "")
        try:
            valid_key = key.startswith("base64:") and len(base64.b64decode(key[7:], validate=True)) == 32
        except ValueError:
            valid_key = False
        require(valid_key, "Invalid application key")
        require(not any(v for k, v in app.items() if k.startswith(("STRIPE_LIVE_", "STRIPE_SECRET_"))),
                "Live Stripe credentials are forbidden")
        require(not any(app.get(k) for k in ("LABSMOBILE_USERNAME", "LABSMOBILE_TOKEN", "LABSMOBILE_WEBHOOK_TOKEN",
                                              "AWS_ACCESS_KEY_ID", "AWS_SECRET_ACCESS_KEY", "AWS_BUCKET",
                                              "MAIL_URL", "MAIL_USERNAME", "MAIL_PASSWORD")),
                "External messaging and storage credentials are forbidden")
        require(not any(v for k, v in app.items() if "VAMO" in k and any(word in k for word in ("SECRET", "TOKEN", "KEY", "CLIENT_ID", "PRINCIPAL"))),
                "Vamo credentials are forbidden")
    require(core["APP_KEY"] != presto["APP_KEY"], "Application keys must differ")
    passwords = [read_private(directory / n) for n in ("core-db-password", "core-db-root", "presto-db-password", "presto-db-root")]
    require(all(len(p) >= 32 for p in passwords) and len(set(passwords)) == 4, "Distinct database passwords required")
    require(core.get("DB_PASSWORD") == passwords[0] and presto.get("DB_PASSWORD") == passwords[2], "Database password mismatch")
    require(core.get("BILLING_LIVE_ENABLED") == "false" and core.get("BILLING_SANDBOX_ENABLED") == "true"
            and core.get("BILLING_ENVIRONMENT") == "sandbox" and core.get("BILLING_SANDBOX_APPS") == "presto",
            "Core must enable only the Presto Sandbox")
    require(core.get("ADMIN_URL") == CORE and core.get("ADMIN_DOMAIN") == "core-staging.caonalabs.com"
            and core.get("CORE_INTERNAL_OAUTH_ENVIRONMENT") == "staging"
            and all(core.get(k) == "true" for k in ("CORE_INTERNAL_IDENTITY_ENABLED", "CORE_INTERNAL_OAUTH_ENABLED",
                                                    "PRESTO_WORKSPACE_ENABLED", "PRESTO_WORKSPACE_STATUS_ENABLED"))
            and presto.get("PRESTO_CAONA_ENABLED") == "true" and presto.get("PRESTO_COMMERCIAL_ENABLED") == "true",
            "Identity and commercial staging flags must be configured")
    require(re.fullmatch(r"rk_test_[A-Za-z0-9]+", core.get("STRIPE_SANDBOX_SECRET_KEY", "")), "Restricted Test key required")
    for key in ("PRODUCT_ID", "MONTHLY_PRICE_ID", "QUARTERLY_PRICE_ID", "SEMIANNUAL_PRICE_ID", "ANNUAL_PRICE_ID", "PORTAL_CONFIGURATION"):
        require(core.get("PRESTO_SANDBOX_" + key), "Incomplete Presto Sandbox catalog")
    require(core.get("PRESTO_SANDBOX_TAX_MODE") == "none", "Use the provisional no-tax Sandbox setting")
    require(presto.get("PRESTO_CAONA_ORIGIN") == CORE and presto.get("PRESTO_CAONA_CALLBACK") == PRESTO + "/auth/caona/callback",
            "OAuth origins do not match")
    proof, status = core.get("PRESTO_WORKSPACE_PROOF_KEY", ""), core.get("PRESTO_WORKSPACE_STATUS_KEY", "")
    require(len(proof) >= 32 and len(status) >= 32 and proof != status
            and proof == presto.get("PRESTO_WORKSPACE_PROOF_KEY") and status == presto.get("PRESTO_WORKSPACE_STATUS_KEY"),
            "Distinct matching workspace keys required")
    try:
        returns = json.loads(core.get("BILLING_APP_RETURN_URLS", ""))
    except (ValueError, TypeError):
        returns = {}
    require(returns.get("sandbox", {}).get("presto") == PRESTO + "/cartera/membresia", "Invalid billing return URL")
    if not bootstrap:
        require(re.fullmatch(r"whsec_[A-Za-z0-9]+", core.get("STRIPE_SANDBOX_WEBHOOK_SECRET", "")), "Webhook signing secret required")
        require(re.fullmatch(r"[0-9a-fA-F-]{36}", presto.get("PRESTO_CAONA_CLIENT_ID", "")), "OAuth client ID required")
        require(re.fullmatch(r"[A-Za-z0-9_-]{43,72}", presto.get("PRESTO_CAONA_CLIENT_SECRET", "")), "OAuth client secret required")


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--config-dir", type=Path, required=True)
    parser.add_argument("--bootstrap", action="store_true", help="Allow not-yet-provisioned OAuth and webhook secrets")
    parser.add_argument("--verify-images", action="store_true", help="Check local image IDs and source labels without pulling")
    args = parser.parse_args()
    try:
        validate(args.config_dir, args.bootstrap)
        if args.verify_images:
            verify_images(dotenv(args.config_dir / "compose.env"))
    except (ValueError, OSError, KeyError, AttributeError, subprocess.SubprocessError):
        print("Staging preflight failed. Check the private configuration against the runbook.", file=sys.stderr)
        sys.exit(1)
    print("Staging configuration passed offline checks. Provider identity still requires verification.")
