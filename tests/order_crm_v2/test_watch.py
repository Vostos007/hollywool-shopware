import json
import unittest
from unittest.mock import patch

from scripts.order_crm_v2_watch import SOURCES, STAGES, Monitor, load, report

NOW = 100000


class WatchTests(unittest.TestCase):
    def setUp(self):
        self.sources = {name: {"complete": True, "as_of": NOW, "rows": []} for name in SOURCES}
        self.snapshot = {"mode": "simulation", "sources": self.sources}

    def check(self):
        return report(self.snapshot, NOW)

    def add(self, name, **row):
        self.sources[name]["rows"].append(row)
        return row

    def paid(self, age=2200):
        self.add("payments", id="p", order="o", paid_at=NOW - age)
        return self.add("orders", id="o", paid_at=NOW - age, state="paid", lines={"a": 2})

    def part(self, part="s", quantity=2):
        return self.add(
            "parts",
            id=part,
            order="o",
            supplier="selected_yarns",
            lines={"a": quantity},
            deadlines={"accepted": NOW, "tracking": NOW, "movement": NOW},
        )

    def event(self, stage):
        self.add("events", id=stage, part="s", stage=stage, at=NOW - 1000)

    def test_empty_vs_incomplete(self):
        self.assertEqual(self.check()["status"], "ok")
        for value in (
            None,
            {},
            {"sources": self.sources},
            {"mode": "live", "sources": self.sources},
        ):
            self.assertEqual(report(value, NOW)["status"], "unknown")
        self.sources["etsy"]["complete"] = False
        self.sources["parts"]["as_of"] -= 301
        self.assertEqual(self.check()["issues"], ["source:etsy:incomplete", "source:parts:stale"])

    def test_late_payment_and_import(self):
        self.add("etsy", id="e", paid_at=NOW - 600)
        self.add("payments", id="p", order="o", paid_at=NOW - 300)
        self.assertEqual(self.check()["issues"], ["missing-import:e", "missing-order:o"])
        self.add(
            "orders", id="o", state="paid", paid_at=NOW - 300, etsy_receipt_id="e", lines={"a": 2}
        )
        self.assertEqual(self.check()["issues"], ["unassigned:o"])
        self.part()
        self.assertEqual(self.check()["issues"], ["submitted:o:s"])

    def test_merge_window(self):
        self.paid(2099)
        self.part()
        self.assertEqual(self.check()["status"], "pending")
        self.sources["payments"]["rows"][0]["paid_at"] -= 1
        self.assertEqual(self.check()["issues"], ["submitted:o:s"])

    def test_each_stage_and_duplicate_replay(self):
        self.paid()
        self.part()
        for stage in STAGES:
            self.assertEqual(self.check()["issues"], [f"{stage}:o:s"])
            self.event(stage)
            self.event(stage)
        self.sources["events"]["rows"].reverse()
        self.assertEqual(self.check()["status"], "ok")
        self.add("events", id="accepted", part="different", stage="accepted", at=NOW)
        self.assertEqual(self.check()["status"], "unknown")

    def test_split_and_overallocation(self):
        self.paid()
        self.part()
        self.part("h", 1)["supplier"] = "plus_h"
        for stage in STAGES:
            self.event(stage)
        self.assertEqual(self.check()["issues"], ["allocation:o", "submitted:o:h"])
        self.sources["parts"]["rows"][0]["lines"]["a"] = 1
        self.add("events", id="x", part="h", stage="submitted", at=NOW - 100)
        self.assertEqual(self.check()["issues"], ["accepted:o:h"])

    def test_manual_and_closed(self):
        order = self.paid()
        order["state"] = "hold"
        self.assertEqual(self.check()["issues"], ["review:o"])
        order["state"] = "closed"
        self.assertEqual(self.check()["status"], "unknown")
        order["closure_evidence"] = "confirmed"
        self.assertEqual(self.check()["status"], "ok")

    def test_missing_rows_cannot_silently_clear(self):
        monitor = Monitor()
        self.paid()
        self.add("etsy", id="e", paid_at=NOW - 700)
        first = monitor.update(self.snapshot, NOW)
        failed = monitor.update(None, NOW)
        self.assertTrue(set(first["issues"]).issubset(failed["issues"]))
        for source in self.sources.values():
            source["rows"].clear()
        self.assertEqual(
            monitor.update(self.snapshot, NOW)["issues"],
            ["disappeared-order:o", "disappeared-receipt:e"],
        )
        self.add("orders", id="o", state="closed", closure_evidence="proof", etsy_receipt_id="e")
        self.assertEqual(monitor.update(self.snapshot, NOW)["status"], "ok")

    def test_paid_order_reverts_to_unpaid_without_payment_row(self):
        monitor = Monitor()
        order = self.paid()
        self.assertEqual(monitor.update(self.snapshot, NOW)["issues"], ["unassigned:o"])
        self.sources["payments"]["rows"].clear()
        order["state"] = "unpaid"
        self.assertEqual(monitor.update(self.snapshot, NOW)["issues"], ["payment-conflict:o"])
        order.update(state="closed", closure_evidence="verified-refund")
        self.assertEqual(monitor.update(self.snapshot, NOW)["status"], "ok")

    def test_inconsistent_evidence(self):
        order = self.paid()
        self.part()
        for stage in STAGES:
            self.event(stage)
        movement = self.sources["events"]["rows"][-1]
        for at in (NOW - 3000, NOW - 1001):
            movement["at"] = at
            self.assertIn("timeline:o:s", self.check()["issues"])
        movement["at"] = NOW
        order["etsy_receipt_id"] = "missing"
        self.assertIn("missing-receipt:o", self.check()["issues"])

    def test_duplicate_keys_cannot_mask_incomplete_data(self):
        raw = json.dumps(self.snapshot)
        for ambiguous in (
            raw.replace('"sources":', '"sources": null, "sources":', 1),
            raw.replace('"complete": true', '"complete": false, "complete": true', 1),
        ):
            with self.subTest(), patch("pathlib.Path.read_text", return_value=ambiguous):
                self.assertEqual(report(load("synthetic"), NOW)["status"], "unknown")
        with patch("pathlib.Path.read_text", return_value=raw):
            self.assertEqual(report(load("synthetic"), NOW)["status"], "ok")

    def test_deep_json_preserves_prior_alert(self):
        monitor = Monitor()
        monitor.previous = {"disappeared-order:o"}
        with patch("pathlib.Path.read_text", return_value="[" * 100000 + "]" * 100000):
            result = monitor.update(load("synthetic"), NOW)
        self.assertEqual(result["status"], "unknown")
        self.assertIn("disappeared-order:o", result["issues"])
