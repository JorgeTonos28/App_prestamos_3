import base64
import os
from pathlib import Path
import tempfile
import unittest

from preflight import validate, verify_images


class PreflightTest(unittest.TestCase):
    def setUp(self):
        self.tmp = tempfile.TemporaryDirectory(prefix="presto-staging-config-")
        self.addCleanup(self.tmp.cleanup)
        self.root = Path(self.tmp.name)
        if os.name != "nt":
            self.root.chmod(0o700)
        examples = Path(__file__).with_name("examples")
        self.values = {}
        for name in ("compose", "core", "presto"):
            lines = (examples / (name + ".env.example")).read_text().splitlines()
            self.values[name] = dict(line.split("=", 1) for line in lines if "=" in line)
        self.values["compose"].update(STAGING_CONFIG_DIR=str(self.root), CORE_IMAGE="example/core@sha256:" + "a" * 64,
                                      PRESTO_IMAGE="example/presto@sha256:" + "b" * 64,
                                      CORE_SOURCE_SHA="c" * 40, PRESTO_SOURCE_SHA="d" * 40,
                                      ACME_EMAIL="operator@example.test", STAGING_ALLOWED_CIDRS="127.0.0.1/32")
        self.values["core"].update(APP_KEY="base64:" + base64.b64encode(b"a" * 32).decode(),
                                   DB_PASSWORD="a" * 32, PRESTO_WORKSPACE_PROOF_KEY="p" * 43,
                                   PRESTO_WORKSPACE_STATUS_KEY="s" * 43, STRIPE_SANDBOX_SECRET_KEY="rk_test_Synthetic",
                                   STRIPE_SANDBOX_WEBHOOK_SECRET="whsec_Synthetic",
                                   PRESTO_SANDBOX_PRODUCT_ID="prod_Synthetic",
                                   PRESTO_SANDBOX_MONTHLY_PRICE_ID="price_Monthly",
                                   PRESTO_SANDBOX_QUARTERLY_PRICE_ID="price_Quarterly",
                                   PRESTO_SANDBOX_SEMIANNUAL_PRICE_ID="price_Semiannual",
                                   PRESTO_SANDBOX_ANNUAL_PRICE_ID="price_Annual",
                                   PRESTO_SANDBOX_PORTAL_CONFIGURATION="bpc_Synthetic")
        self.values["presto"].update(APP_KEY="base64:" + base64.b64encode(b"b" * 32).decode(),
                                     DB_PASSWORD="b" * 32, PRESTO_WORKSPACE_PROOF_KEY="p" * 43,
                                     PRESTO_WORKSPACE_STATUS_KEY="s" * 43,
                                     PRESTO_CAONA_CLIENT_ID="12345678-1234-1234-1234-123456789abc",
                                     PRESTO_CAONA_CLIENT_SECRET="c" * 43)
        for name, value in (("core-db-password", "a" * 32), ("core-db-root", "c" * 32),
                            ("presto-db-password", "b" * 32), ("presto-db-root", "d" * 32)):
            self.write(name, value)
        self.save()

    def write(self, name, value):
        path = self.root / name
        path.write_text(value, encoding="utf-8")
        if os.name != "nt":
            path.chmod(0o600)

    def save(self):
        for name, values in self.values.items():
            self.write(name + ".env", "\n".join(f"{k}={v}" for k, v in values.items()) + "\n")

    def test_valid_and_bootstrap(self):
        validate(self.root)
        self.values["presto"]["PRESTO_CAONA_CLIENT_SECRET"] = ""
        self.values["core"]["STRIPE_SANDBOX_WEBHOOK_SECRET"] = ""
        self.save()
        validate(self.root, bootstrap=True)
        with self.assertRaises(ValueError):
            validate(self.root)

    def test_rejects_unsafe_configurations(self):
        for section, key, value in (("core", "STRIPE_SANDBOX_SECRET_KEY", "rk_live_Synthetic"),
                                    ("core", "BILLING_SANDBOX_APPS", "presto,vamo"),
                                    ("presto", "DB_HOST", "production"),
                                    ("presto", "APP_KEY", self.values["core"]["APP_KEY"]),
                                    ("presto", "PRESTO_WORKSPACE_STATUS_KEY", "mismatch"),
                                    ("presto", "LABSMOBILE_TOKEN", "synthetic"),
                                    ("core", "AWS_SECRET_ACCESS_KEY", "synthetic"),
                                    ("core", "CORE_INTERNAL_VAMO_LIVE_SERVICE_CLIENT_ID", "synthetic"),
                                    ("compose", "STAGING_ALLOWED_CIDRS", "0.0.0.0/0"),
                                    ("compose", "CORE_IMAGE", "example/core:latest")):
            old = self.values[section].get(key, "")
            self.values[section][key] = value
            self.save()
            with self.subTest(key=key), self.assertRaises(ValueError):
                validate(self.root)
            self.values[section][key] = old
        self.save()

    def test_image_provenance(self):
        compose = self.values["compose"]
        images = {compose["CORE_IMAGE"]: {"labels": {"com.caona.app": "core", "org.opencontainers.image.revision": "c" * 40}},
                  compose["PRESTO_IMAGE"]: {"labels": {"com.caona.app": "presto", "org.opencontainers.image.revision": "d" * 40}}}
        verify_images(compose, images.__getitem__)
        images[compose["PRESTO_IMAGE"]]["labels"]["com.caona.app"] = "core"
        with self.assertRaises(ValueError):
            verify_images(compose, images.__getitem__)


if __name__ == "__main__":
    unittest.main()
