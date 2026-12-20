"""Regression proofs for review round one, using raw fixture input."""

import json
import subprocess

import pytest

from tests.shopware import yarn_substitute_report_helpers as mirror
from tests.shopware.test_yarn_substitute_rules import FIXTURE, ROOT, fields, verdict


def raw_php(payload):
    result = subprocess.run(
        ["php", str(ROOT / "tests/shopware/yarn_substitute_raw_runtime.php")],
        input=json.dumps(payload), capture_output=True, text=True, check=False,
    )
    assert result.returncode == 0, result.stderr
    return json.loads(result.stdout)


def raw(specs=None, properties=None):
    return {"name": "Wool", "specs": specs or {"composition": "100% Wool", "yardage_meters": 100, "ball_weight_grams": 50}, "properties": properties or {}}


def test_super_chunky_rejects_cyc_five():
    a = raw(properties={"Yarn weight (CYC)": ["Super Chunky"]})
    b = raw(properties={"Yarn weight (CYC)": ["Chunky"]})
    assert raw_php([[a, b]]) == [None]


@pytest.mark.parametrize("size", [1, 40, 630])
def test_property_query_count_is_constant(size):
    assert raw_php({"pool": [f"{i:032x}" for i in range(size)]}) == 1


def test_raw_zero_gauge_uses_property_fallback():
    a = raw(specs={"composition": "100% Wool", "yardage_meters": 100, "ball_weight_grams": 50, "gauge_stitches_min_per_10cm": 0, "gauge_stitches_max_per_10cm": 0}, properties={"Gauge": ["20–22"]})
    b = raw(properties={"Gauge": ["24"]})
    assert raw_php([[a, b]]) == [None]
    assert raw_php([[a, a]])[0]["rank"] == [0, 0, 0]


def test_numeric_strings_match_php():
    candidate = {key: str(value) if isinstance(value, (int, float)) else value for key, value in fields().items()}
    assert verdict(fields(), candidate)["rank"] == [0, 0, 0]


def test_all_snapshot_cyc_labels_and_unknown():
    rows = json.loads(FIXTURE.read_text())
    labels = {v for row in rows for v in row["properties"].get("Yarn weight (CYC)", [])}
    expected_cyc = {
        "Lace": 0, "Light Fingering": 0, "Fingering": 1, "Sport": 2,
        "DK": 3, "Worsted": 4, "Aran": 4, "Bulky": 5, "Chunky": 5,
        "Super Bulky": 6, "Super Chunky": 6,
    }
    assert labels == expected_cyc.keys()
    pairs, expected = [], []
    for label in sorted(labels | {"unknown"}):
        for cyc in range(8):
            a = raw(properties={"Yarn weight (CYC)": [label]})
            b = raw()
            b["specs"]["yarn_weight"] = cyc
            pairs.append([a, b])
            expected.append(label == "unknown" or expected_cyc[label] == cyc)
    assert [value is not None for value in raw_php(pairs)] == expected


def test_numeric_cyc_and_sales_unit_are_read():
    a = raw(properties={"Yarn weight (CYC)": ["3"], "Sales unit": ["50 g"]})
    a["specs"].pop("ball_weight_grams")
    b = raw(properties={"Yarn weight (CYC)": ["4"]})
    assert raw_php([[a, b]]) == [None]
    b["properties"]["Yarn weight (CYC)"] = ["3"]
    assert raw_php([[a, b]])[0]["rank"] == [0, 0, 0]
    a["properties"]["Sales unit"] = ["100 g"]
    assert raw_php([[a, b]]) == [None]
