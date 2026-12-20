"""Owner's 09.11 compatibility gates, exercised against real PHP offline."""

import json
import re
import subprocess
from pathlib import Path

import pytest
from scripts.yarn_substitutes_report import MATCHER
from tests.shopware.yarn_substitute_report_helpers import fixture_fields, rank

from tests.shopware import yarn_substitute_report_helpers as mirror

ROOT = Path(__file__).resolve().parents[2]
PREFIX = "hollywool_yarn_specs_"


def fields(**changes):
    values = {
        "composition": "100% Wool",
        "yardage_meters": 100,
        "ball_weight_grams": 50,
        "gauge_stitches_min_per_10cm": 20,
        "gauge_stitches_max_per_10cm": 22,
        "needle_size_min": 3,
        "needle_size_max": 4,
        "yarn_weight": 3,
    }
    values.update(changes)
    return {PREFIX + key: value for key, value in values.items() if value is not None}


def verdict(source, candidate):
    result = subprocess.run(
        ["php", str(ROOT / "tests/shopware/yarn_substitute_rules_runtime.php")],
        input=json.dumps([[source, candidate]]),
        capture_output=True,
        text=True,
        check=False,
    )
    assert result.returncode == 0, result.stderr
    return json.loads(result.stdout)[0]


@pytest.mark.parametrize(
    "changes",
    [
        {"yardage_meters": 112},
        {"ball_weight_grams": None},
        {"composition": None},
        {"yarn_weight": 1},
        {"needle_size_min": 4.5, "needle_size_max": 5},
        {"gauge_stitches_min_per_10cm": 23, "gauge_stitches_max_per_10cm": 24},
    ],
)
def test_reject_incompatible_candidate(changes):
    assert verdict(fields(), fields(**changes)) is None


@pytest.mark.parametrize(
    "changes",
    [
        {"yardage_meters": None},
        {"composition": None},
        {"ball_weight_grams": None},
    ],
)
def test_missing_required_source_data(changes):
    assert verdict(fields(**changes), fields()) is None


@pytest.mark.parametrize(
    "changes",
    [
        {"yardage_meters": 108},
        {"yardage_meters": 110},
        {"needle_size_min": None, "needle_size_max": None},
        {"yarn_weight": None},
    ],
)
def test_compatible_candidate(changes):
    assert verdict(fields(), fields(**changes)) is not None


def test_weight_priority_and_missing_value_fallback():
    source = fields(skein_weight_grams=100)
    assert verdict(source, fields()) is not None
    fallback = fields(ball_weight_grams=0, skein_weight_grams=50)
    assert verdict(fallback, fields()) is not None


def test_invalid_fractional_cyc_is_unknown():
    assert verdict(fields(), fields(yarn_weight=1.5)) is not None
    assert rank(fields(), fields(yarn_weight=1.5)) is not None


def test_source_without_gauge_does_not_filter_or_score_gauge():
    source = fields(gauge_stitches_min_per_10cm=None, gauge_stitches_max_per_10cm=None)
    assert verdict(source, fields()) is not None


def test_character_is_a_symmetric_gate():
    smooth = fields(composition="75% Wool, 25% Nylon")
    fancy = fields(composition="75% Wool, 25% Nylon")
    fancy["name"] = "Bouclé"
    assert verdict(smooth, fancy) is None
    assert verdict(fancy, smooth) is None


def test_dominant_animal_plant_gate_even_with_same_fibres():
    assert (
        verdict(
            fields(composition="60% Wool, 40% Cotton"), fields(composition="40% Wool, 60% Cotton")
        )
        is None
    )


FIXTURE = ROOT / "tests/fixtures/yarn_substitutes/yarn_specs_live_20261109.json"


def catalog():
    return {row["productNumber"]: fixture_fields(row) for row in json.loads(FIXTURE.read_text())}


@pytest.mark.parametrize(
    ("source", "candidate", "passes"),
    [
        ("HW-BCGARN-semilla-melange-gots", "HW-BCGARN-semilla-pura-gots", True),
        ("HW-WESTYORKSHIRESPINNERS-wys_bfl_dk", "HW-WESTYORKSHIRESPINNERS-wys_bopeep_ply", False),
        ("HW-BCGARN-alba-gots", "HW-BCGARN-semilla-melange-gots", False),
        ("HW-KREMKE-kid-cotton", "HW-WESTYORKSHIRESPINNERS-wys_bfl_dk", False),
        ("HW-AMANO-andes-alpaka-merino", "HW-BCGARN-semilla-melange-gots", False),
    ],
)
def test_real_catalog_pairs(source, candidate, passes):
    rows = catalog()
    assert (verdict(rows[source], rows[candidate]) is not None) is passes


def test_rank_is_lexicographic_not_weighted_composition_first():
    source = fields(composition="75% Wool, 25% Nylon")
    candidates = [
        {
            "number": "D",
            "tier": "exact",
            "fields": fields(
                composition="75% Wool, 25% Nylon",
                gauge_stitches_min_per_10cm=21,
                gauge_stitches_max_per_10cm=23,
            ),
        },
        {
            "number": "C",
            "tier": "close",
            "fields": fields(composition="80% Wool, 20% Nylon", yardage_meters=108),
        },
        {
            "number": "B",
            "tier": "exact",
            "fields": fields(composition="75% Wool, 25% Nylon", yardage_meters=108),
        },
        {
            "number": "A",
            "tier": "exact",
            "fields": fields(composition="75% Wool, 25% Nylon", yardage_meters=108),
        },
        {"number": "E", "tier": "close", "fields": fields(composition="80% Wool, 20% Nylon")},
    ]
    result = subprocess.run(
        ["php", str(ROOT / "tests/shopware/yarn_substitute_order_runtime.php")],
        input=json.dumps({"source": source, "candidates": candidates}),
        capture_output=True,
        text=True,
        check=False,
    )
    assert result.returncode == 0, result.stderr
    assert json.loads(result.stdout) == ["E", "A", "B", "C", "D"]


@pytest.mark.parametrize(
    ("value", "kind", "expected"),
    [
        ("20\u201322 sts / 10 cm", "gauge", [20, 22]),
        ("3,5 — 4,0 mm", "needle", [3.5, 4]),
        ("4 mm", "needle", [4, 4]),
        ("22 sts / 10 cm", "gauge", [22, 22]),
        ("size 4 or 5", "needle", None),
        ("22 sts / 10 cm, 30 rows", "gauge", None),
        ("4\u20133 mm", "needle", None),
        ("", "gauge", None),
    ],
)
def test_property_parser_does_not_take_first_number(value, kind, expected):
    matcher_path = MATCHER
    harness = """
require $argv[1];
$class = "Hollywool\\\\Perf\\\\Storefront\\\\YarnSubstitute\\\\YarnSubstituteMatcher";
$m = (new ReflectionClass($class))->newInstanceWithoutConstructor();
echo json_encode($m->parsePropertyRange($argv[2], $argv[3]), JSON_THROW_ON_ERROR);
"""
    result = subprocess.run(
        ["php", "-r", harness, str(matcher_path), value, kind],
        capture_output=True,
        text=True,
        check=False,
    )
    assert result.returncode == 0, result.stderr
    assert json.loads(result.stdout) == expected


def test_php_constants_equal_document_and_report():
    php = MATCHER.read_text()
    document = (ROOT / "docs/kb/YARN_SUBSTITUTE_RULES.md").read_text()
    for name in (
        "METERS_PER_100G_TOLERANCE",
        "FIBRE_JACCARD_MIN",
        "FIBRE_SHARE_GAP_PP",
        "DOMINANT_SHARE_PP",
        "CHARACTER_SHARE_PP",
    ):
        number = float(re.search(rf"const {name} = ([0-9.]+);", php)[1])
        written = float(re.search(rf"\| `{name}` \| ([0-9.]+) \|", document)[1])
        assert number == written
