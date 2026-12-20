"""Property precedence and full offline snapshot regressions."""

import json
import subprocess
from pathlib import Path

import pytest
from scripts.yarn_substitutes_report import report

ROOT = Path(__file__).resolve().parents[2]
FIXTURE = ROOT / "tests/fixtures/yarn_substitutes/yarn_specs_live_full_20261109.json"


def prepare(properties, specs=None):
    result = subprocess.run(
        ["php", str(ROOT / "scripts/yarn_substitutes_runtime.php"),
         str(ROOT / "shopware/custom/plugins/HollywoolPerf/src/Storefront/YarnSubstitute/YarnSubstituteMatcher.php")],
        input=json.dumps([{"productNumber": "test", "name": "test", "stock": 1,
                           "properties": properties, "specs": specs or {}}]),
        capture_output=True, text=True, check=True,
    )
    return json.loads(result.stdout)["yarns"][0]["specs"]


@pytest.mark.parametrize("reverse", [False, True])
def test_composition_wins_over_material(reverse):
    pairs = [("Composition", ["100% Wool"]), ("Material", ["100% Cotton"])]
    properties = dict(reversed(pairs) if reverse else pairs)
    assert prepare(properties)["hollywool_yarn_specs_composition"] == "100% Wool"
    assert prepare(properties, {"composition": "100% Silk"})[
        "hollywool_yarn_specs_composition"
    ] == "100% Silk"


@pytest.mark.parametrize("group,other,a,b,field", [
    ("Gauge", "Yarn gauge", "20", "28", "gauge_stitches_min_per_10cm"),
    ("Needle size", "Needles", "3", "4", "needle_size_min"),
    ("Yarn meterage", "Length", "100", "200", "yardage_meters"),
])
@pytest.mark.parametrize("conflict", [False, True])
def test_alias_conflict_unknown(group, other, a, b, field, *, conflict):
    specs = prepare({group: [a], other: [b if conflict else a]})
    if conflict:
        assert "hollywool_yarn_specs_" + field not in specs
    else:
        assert specs["hollywool_yarn_specs_" + field] == int(a)


@pytest.mark.parametrize("fact,groups,values", [
    ("gauge", ["Gauge", "Yarn gauge"], ["20", "28"]),
    ("needles", ["Needle size", "Needles"], ["3", "4"]),
    ("cyc", ["Yarn weight (CYC)", "Yarn weight (CYC)"], ["3", "6"]),
    ("meterage", ["Yarn meterage", "Length"], ["100", "200"]),
    ("weight", ["Sales unit", "Yarn ball weight"], ["50 g", "100 g"]),
    ("composition", ["Composition", "Zusammensetzung"], ["100% Wool", "100% Cotton"]),
])
@pytest.mark.parametrize("conflict", [False, True])
def test_conflicted_card_never_participates(fact, groups, values, conflict):
    props = {"Composition": ["100% Cotton" if fact == "composition" else "100% Wool"],
             "Yarn meterage": ["100"], "Sales unit": ["50 g"]}
    props[groups[0]] = [values[0]]
    if groups[0] == groups[1]:
        props[groups[0]] = values if conflict else [values[0], values[0]]
    else:
        props[groups[1]] = [values[1] if conflict else values[0]]
    candidate = {"Composition": ["100% Cotton" if fact == "composition" and conflict else "100% Wool"],
                 "Yarn meterage": ["100"], "Sales unit": ["50 g"]}
    if fact == "gauge":
        candidate["Gauge"] = ["24" if conflict else "20"]
    rows = [{"productNumber": pn, "name": pn, "stock": 1, "specs": {}, "properties": p}
            for pn, p in [("a", props), ("b", candidate)]]
    output = report(rows)
    pairs = {(r["source"], sub["productNumber"]) for r in output["yarns"] for sub in r["substitutes"]}
    assert pairs == (set() if conflict else {("a", "b"), ("b", "a")})
    assert output["yarns"][0]["conflicts"] == ([fact] if conflict else [])


@pytest.mark.parametrize("properties", [
    {"Material": ["wool", "cotton"]},
    {"Composition": ["Wool", "Cotton"]},
    {"Material": ["wool"], "материал": ["Cotton"]},
    {"Composition": ["Wool"], "Zusammensetzung": ["Cotton"]},
])
def test_bare_composition_conflict_never_participates(properties):
    facts = {"Yarn meterage": ["100"], "Sales unit": ["50 g"]}
    rows = [{"productNumber": pn, "name": pn, "stock": 1, "specs": {},
             "properties": {**facts, **props}}
            for pn, props in [("a", properties), ("b", {"Composition": ["Cotton"]})]]
    output = report(rows)
    assert output["yarns"][0]["conflicts"] == ["composition"]
    assert all(not row["substitutes"] for row in output["yarns"])


@pytest.mark.parametrize("properties,expected", [
    ({"Material": [" wool "], "Материал": ["Wool"]}, "Wool"),
    ({"Material": ["wool", "viscose"],
      "Composition": ["70% viscose, 30% wool"]}, "70% Viscose, 30% Wool"),
    ({"Composition": ["100% wool"], "Zusammensetzung": ["100% Wool"]}, "100% Wool"),
])
def test_composition_identity_preserves_agreement_and_priority(properties, expected):
    rows = [{"productNumber": pn, "name": pn, "stock": 1, "specs": {},
             "properties": {"Yarn meterage": ["100"], "Sales unit": ["50 g"], **props}}
            for pn, props in [("a", properties), ("b", {"Composition": [expected]})]]
    output = report(rows)
    assert output["yarns"][0]["conflicts"] == []
    assert prepare(properties)["hollywool_yarn_specs_composition"] == expected
    assert {(row["source"], sub["productNumber"])
            for row in output["yarns"] for sub in row["substitutes"]} == (
                {("a", "b"), ("b", "a")} if "%" in expected else set())


@pytest.mark.parametrize("reverse", [False, True])
@pytest.mark.parametrize("groups", [("Composition", "Composition"),
                                    ("Composition", "Zusammensetzung"),
                                    ("состав", "Composition")])
@pytest.mark.parametrize("a,b,conflict", [
    ("100% viscose", "100% lyocell", True),
    ("100% tencel", "100% modal", True),
    ("100% wool", "100% cotton", True),
    ("100% wool", "100% alpaca", True),
    ("70% wool, 30% cotton", "30% wool, 70% cotton", True),
    ("100% polyamide", "100% nylon", False),
    ("100% acrylic", "100% polyacrylic", False),
    ("100% viscose", "100% viskose", False),
])
def test_fibre_identity_not_substitution_class(reverse, groups, a, b, conflict):
    items = [(groups[0], [a]), (groups[1], [b])]
    if groups[0] == groups[1]:
        items = [(groups[0], [b, a] if reverse else [a, b])]
    elif reverse:
        items.reverse()
    common = {"Yarn meterage": ["100"], "Sales unit": ["50 g"]}
    rows = [{"productNumber": pn, "name": pn, "stock": 1, "specs": {},
             "properties": {**common, **props}}
            for pn, props in [("a", dict(items)), ("b", {"Composition": [b]})]]
    output = report(rows)
    assert output["yarns"][0]["conflicts"] == (["composition"] if conflict else [])
    assert sum(len(y["substitutes"]) for y in output["yarns"]) == (0 if conflict else 2)


def test_uppercase_cyrillic_composition_remains_unknown():
    # Ограничение базы: чтение кириллических заглавных имён — отдельная задача.
    properties = {"Состав": ["100% Wool"]}
    assert "hollywool_yarn_specs_composition" not in prepare(properties)
    common = {"Yarn meterage": ["100"], "Sales unit": ["50 g"]}
    rows = [{"productNumber": pn, "name": pn, "stock": 1, "specs": {},
             "properties": {**common, **props}}
            for pn, props in [("a", properties), ("b", {"Composition": ["100% Wool"]})]]
    output = report(rows)
    assert output["yarns"][0]["conflicts"] == []
    assert all(not row["substitutes"] for row in output["yarns"])


def test_single_distinct_fibres_still_substitute():
    rows = [{"productNumber": pn, "name": pn, "stock": 1,
             "properties": {},
             "specs": {"composition": comp, "yardage_meters": 100, "ball_weight_grams": 50}}
            for pn, comp in [("a", "100% viscose"), ("b", "100% lyocell")]]
    assert sum(len(y["substitutes"]) for y in report(rows)["yarns"]) == 2


@pytest.mark.parametrize("gauge,count", [("20", 2), ("28", 0)])
def test_supplier_gauge_alias_pairs(gauge, count):
    rows = [{"productNumber": pn, "name": pn, "stock": 1,
             "specs": {"composition": "100% wool", "yardage_meters": 100, "ball_weight_grams": 50},
             "properties": {group: [value]}}
            for pn, group, value in [("a", "Gauge", "20"), ("b", "Yarn gauge", gauge)]]
    assert sum(len(y["substitutes"]) for y in report(rows)["yarns"]) == count


def test_variant_inherits_parent_property_conflict():
    result = subprocess.run(
        ["php", str(ROOT / "tests/shopware/yarn_subs_variant_probe.php"),
         str(ROOT / "shopware/custom/plugins/HollywoolPerf/src/Storefront/YarnSubstitute/YarnSubstituteMatcher.php")],
        capture_output=True, text=True, check=True,
    )
    assert json.loads(result.stdout) == {"combined": 0, "tiers": 0}


def test_material_fallback():
    assert prepare({"Material": ["100% Cotton"]})[
        "hollywool_yarn_specs_composition"
    ] == "100% Cotton"


def test_yarn_gauge():
    specs = prepare({"Yarn gauge": ["20-22"]})
    assert specs["hollywool_yarn_specs_gauge_stitches_min_per_10cm"] == 20
    assert specs["hollywool_yarn_specs_gauge_stitches_max_per_10cm"] == 22


def test_full_snapshot_order_independent(tmp_path):
    rows = json.loads(FIXTURE.read_text())
    for row in rows:
        row["properties"] = dict(reversed(list(row["properties"].items())))
    swapped = tmp_path / "swapped.json"
    swapped.write_text(json.dumps(rows))
    counts = []
    for fixture in (FIXTURE, swapped):
        result = subprocess.run(
            ["python3", str(ROOT / "scripts/yarn_classification_report.py"),
             "--fixture", str(fixture)], capture_output=True, text=True, check=True,
        )
        yarns = json.loads(result.stdout)["yarns"]
        counts.append((sum(bool(y["substitutes"]) for y in yarns),
                       sum(len(y["substitutes"]) for y in yarns)))
    # Conflicting needle facts remove ten pairs; ordering must remain stable.
    assert counts == [(304, 1118), (304, 1118)]
