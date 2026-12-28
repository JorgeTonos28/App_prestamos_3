import importlib.util
from pathlib import Path
import unittest

spec = importlib.util.spec_from_file_location("stripe_verification", Path(__file__).with_name("verify-stripe.py"))
module = importlib.util.module_from_spec(spec)
spec.loader.exec_module(module)


class StripeVerificationTest(unittest.TestCase):
    def setUp(self):
        self.config = {
            "STRIPE_SANDBOX_SECRET_KEY": "rk_test_Synthetic",
            "PRESTO_SANDBOX_PRODUCT_ID": "prod_Synthetic",
            "PRESTO_SANDBOX_PORTAL_CONFIGURATION": "bpc_Synthetic",
        }
        self.responses = {
            "account": {"id": module.ACCOUNT},
            "products/prod_Synthetic": {"livemode": False, "active": True,
                                         "metadata": {"caona_app": "presto", "environment": "sandbox"}},
            "billing_portal/configurations/bpc_Synthetic": {"livemode": False, "active": True, "name": "Presto Sandbox"},
        }
        for cadence, amount, interval, count in module.PLANS:
            price = "price_" + cadence
            self.config["PRESTO_SANDBOX_" + cadence + "_PRICE_ID"] = price
            self.responses["prices/" + price] = {"livemode": False, "active": True, "product": "prod_Synthetic",
                                                "currency": "usd", "unit_amount": amount, "tax_behavior": "exclusive",
                                                "recurring": {"interval": interval, "interval_count": count}}

    def test_catalog_matches(self):
        module.verify(self.config, self.responses.__getitem__)

    def test_rejects_wrong_account_or_live_price(self):
        self.responses["account"]["id"] = "acct_Other"
        with self.assertRaises(ValueError):
            module.verify(self.config, self.responses.__getitem__)
        self.responses["account"]["id"] = module.ACCOUNT
        self.responses["prices/price_MONTHLY"]["livemode"] = True
        with self.assertRaises(ValueError):
            module.verify(self.config, self.responses.__getitem__)

    def test_rejects_live_key_before_network(self):
        self.config["STRIPE_SANDBOX_SECRET_KEY"] = "rk_live_Synthetic"
        with self.assertRaises(ValueError):
            module.verify(self.config, lambda _: self.fail("Unexpected network call"))
