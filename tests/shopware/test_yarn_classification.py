"""Offline passport behavior, using the same PHP as substitutions."""

import json
import subprocess

import pytest
from scripts.yarn_classification_report import report
from scripts.yarn_substitutes_report import ROOT
from scripts.yarn_substitutes_report import report as substitutes
from tests.shopware.test_yarn_substitute_rules import FIXTURE


def classify(specs):
    result = subprocess.run(
        ["php", str(ROOT / "tests/shopware/yarn_classification_runtime.php")],
        input=json.dumps(specs),
        text=True,
        capture_output=True,
        check=True,
    )
    return json.loads(result.stdout)


@pytest.mark.parametrize(
    "gauge,group",
    [
        (13, "le13"),
        (14, "14-17"),
        (17, "14-17"),
        (18, "18-21"),
        (21, "18-21"),
        (22, "22-25"),
        (25, "22-25"),
        (26, "26-29"),
        (29, "26-29"),
        (30, "ge30"),
    ],
)
def test_band_edges(gauge, group):
    assert (
        classify({"gauge_stitches_min_per_10cm": gauge, "gauge_stitches_max_per_10cm": gauge})[
            "group"
        ]
        == group
    )


@pytest.mark.parametrize(
    "gauge,needle,status",
    [(20.5, 20, "conflict"), (32.5, 20, "conflict"), (20.5, 5, "known")],
)
def test_fractional_gauge_needle_diagnostics(gauge, needle, status):
    result = classify(
        {
            "gauge_stitches_min_per_10cm": gauge,
            "gauge_stitches_max_per_10cm": gauge,
            "needle_size_min": needle,
            "needle_size_max": needle,
        }
    )
    assert result["passport"]["needles"]["status"] == status
    assert ("needle-gauge" in result["flags"]) == (status == "conflict")


@pytest.mark.parametrize(
    "composition,status",
    [
        ("1100% Wool", "conflict"),
        ("-100% Wool", "conflict"),
        ("x100% Wool", "conflict"),
        ("60% Wool 50% Acryl", "conflict"),
        ("100% Wool", "known"),
        ("80% Wool, 20% Nylon", "known"),
        ("50,5% Wool 49,5% Silk", "known"),
    ],
)
def test_composition_percentage_validity(composition, status):
    result = classify({"composition": composition})
    assert result["passport"]["composition"]["status"] == status
    assert ("composition-total" in result["flags"]) == (status == "conflict")


def test_unknown_is_not_guessed():
    output = classify({})
    assert output["group"] == "no-gauge"
    assert output["completeness"] == 0
    assert all(fact["status"] == "unknown" for fact in output["passport"].values())
    assert output["subgroup"] is None


def test_regia_conflict_and_bad_composition():
    output = classify(
        {
            "composition": "75% Wool, 20% Nylon",
            "yarn_weight": 3,
            "gauge_stitches_min_per_10cm": 30,
            "gauge_stitches_max_per_10cm": 30,
            "needle_size_min": 8,
            "needle_size_max": 9,
            "yardage_meters": 420,
            "ball_weight_grams": 100,
        }
    )
    assert {"cyc-gauge", "cyc-meterage", "composition-total", "needle-gauge"} <= set(
        output["flags"]
    )
    assert output["passport"]["cyc"]["status"] == "conflict"
    assert output["passport"]["composition"]["status"] == "conflict"


def test_report_keeps_matcher_neighbors():
    rows = json.loads(FIXTURE.read_text())[:12]
    expected = substitutes(rows)
    actual = report(rows)
    assert [r["substitutes"] for r in actual["yarns"]] == [
        r["substitutes"] for r in expected["yarns"]
    ]
    assert sum(actual["summary"]["groups"].values()) == len(rows)


@pytest.mark.parametrize(
    "composition,name,subgroup",
    [
        ("100% Wool", "plain", "animal-smooth"),
        ("100% Cotton", "plain", "plant-smooth"),
        ("100% Nylon", "plain", "synthetic-smooth"),
        ("50% Wool, 50% Cotton", "plain", "blend-smooth"),
        ("70% Mohair, 30% Silk", "plain", "animal-fluffy"),
        ("100% Wool", "Bouclé", "animal-novelty"),
    ],
)
def test_shared_fiber_character(composition, name, subgroup):
    assert classify({"composition": composition, "name": name})["subgroup"] == subgroup


def test_partial_composition_is_not_known():
    result = classify({"composition": "100% Wool, 100% Unobtainium"})
    assert result["passport"]["composition"]["status"] == "conflict"
    assert "composition-total" in result["flags"]


def test_zero_share_does_not_change_fiber_class():
    assert classify({"composition": "0% Mohair, 100% Nylon"})["subgroup"] == "synthetic-smooth"


def test_real_pairs_use_matcher_verdicts():
    numbers = {
        "HW-BCGARN-semilla-melange-gots",
        "HW-BCGARN-semilla-pura-gots",
        "HW-BCGARN-alba-gots",
    }
    rows = [row for row in json.loads(FIXTURE.read_text()) if row["productNumber"] in numbers]
    output = report(rows)
    source = next(
        row for row in output["yarns"] if row["source"] == "HW-BCGARN-semilla-melange-gots"
    )
    neighbors = {row["productNumber"] for row in source["substitutes"]}
    assert "HW-BCGARN-semilla-pura-gots" in neighbors
    assert "HW-BCGARN-alba-gots" not in neighbors
