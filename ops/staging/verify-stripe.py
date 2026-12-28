"""Read-only verification of the configured, authorized Presto Stripe Test catalog."""

import argparse
import json
from pathlib import Path
import re
import sys
import urllib.error
import urllib.request

from preflight import dotenv, require

ACCOUNT = "acct_1U9u5q3zeQolFQK8"
PLANS = (("MONTHLY", 3900, "month", 1), ("QUARTERLY", 11115, "month", 3),
         ("SEMIANNUAL", 19890, "month", 6), ("ANNUAL", 37440, "year", 1))


class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *_):
        return None


def verify(config, fetch=None):
    key = config.get("STRIPE_SANDBOX_SECRET_KEY", "")
    require(re.fullmatch(r"rk_test_[A-Za-z0-9]+", key), "Restricted Test key required")
    if fetch is None:
        opener = urllib.request.build_opener(NoRedirect())

        def fetch(path):
            request = urllib.request.Request("https://api.stripe.com/v1/" + path,
                                             headers={"Authorization": "Bearer " + key})
            with opener.open(request, timeout=20) as response:
                return json.loads(response.read(1_000_001))

    product = config.get("PRESTO_SANDBOX_PRODUCT_ID", "")
    portal = config.get("PRESTO_SANDBOX_PORTAL_CONFIGURATION", "")
    require(re.fullmatch(r"prod_[A-Za-z0-9]+", product) and re.fullmatch(r"bpc_[A-Za-z0-9]+", portal),
            "Invalid catalog references")
    require(fetch("account").get("id") == ACCOUNT, "Unexpected Stripe account")
    p = fetch("products/" + product)
    require(p.get("livemode") is False and p.get("active") is True and p.get("metadata", {}).get("caona_app") == "presto"
            and p.get("metadata", {}).get("environment") == "sandbox", "Unexpected product")
    for cadence, amount, interval, count in PLANS:
        price = config.get("PRESTO_SANDBOX_" + cadence + "_PRICE_ID", "")
        require(re.fullmatch(r"price_[A-Za-z0-9]+", price), "Invalid price reference")
        p = fetch("prices/" + price)
        recurrence = p.get("recurring") or {}
        require(p.get("livemode") is False and p.get("active") is True and p.get("product") == product
                and p.get("currency") == "usd" and p.get("unit_amount") == amount and p.get("tax_behavior") == "exclusive"
                and recurrence.get("interval") == interval and recurrence.get("interval_count") == count,
                "Price mismatch")
    p = fetch("billing_portal/configurations/" + portal)
    require(p.get("livemode") is False and p.get("active") is True and p.get("name") == "Presto Sandbox", "Portal mismatch")


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--config-dir", type=Path, required=True)
    parser.add_argument("--execute-test-read", action="store_true", required=True)
    args = parser.parse_args()
    try:
        verify(dotenv(args.config_dir / "core.env"))
    except (ValueError, OSError, KeyError, AttributeError, urllib.error.URLError):
        print("Stripe Test verification failed. Check account access and private configuration.", file=sys.stderr)
        sys.exit(1)
    print("Authorized Stripe Test account and Presto catalog verified.")
