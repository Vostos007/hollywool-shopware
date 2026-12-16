"""Tests for the S3 weight/thickness attribute-search dictionary.

The dictionary (weight) is DATA consumed by the
S0 synonym mechanism. These tests prove the file is internally consistent and
that its own verification query list is answerable from the dictionary alone,
with no live services.
"""

from __future__ import annotations

import json
import re
from pathlib import Path

import pytest

REPO_ROOT = Path(__file__).resolve().parents[2]
DICT_PATH = REPO_ROOT / "config" / "search_synonyms" / "weight.json"
LOCALES = ["en-GB", "de-DE", "fr-FR", "ru-RU"]
HEX32 = re.compile(r"^[0-9a-f]{32}$")


@pytest.fixture(scope="module")
def doc() -> dict:
    return json.loads(DICT_PATH.read_text(encoding="utf-8"))


def test_schema_top_level(doc: dict) -> None:
    assert doc["_schema"] == "1"
    assert doc["type"] == "weight"
    assert doc["locales"] == LOCALES
    assert isinstance(doc["canonical"], list) and doc["canonical"]
    assert set(doc["intents"]) == {"thick", "thin"}
    assert set(doc["numeric_axes"]) == {
        "needle_size_mm", "meterage_m", "meterage_band_m_per_50g",
    }
    assert set(doc["queries"]) == set(LOCALES)


def test_canonical_classes_are_the_live_cyc_set(doc: dict) -> None:
    names = sorted(c["live_name"] for c in doc["canonical"])
    assert names == sorted([
        "Lace", "Light Fingering", "Fingering", "Sport", "DK", "Worsted",
        "Aran", "Chunky", "Bulky", "Super Bulky", "Super Chunky",
    ])
    for c in doc["canonical"]:
        assert c["group"] == "Yarn weight (CYC)"
        assert HEX32.match(c["id"])
    ids = [c["id"] for c in doc["canonical"]]
    assert len(ids) == len(set(ids))


def test_terms_normalized_and_unique_per_locale(doc: dict) -> None:
    seen: dict[str, dict[str, str]] = {}
    for c in doc["canonical"]:
        terms = c["terms"]
        assert set(terms) == set(LOCALES)
        for loc in LOCALES:
            assert terms[loc], f"{c['live_name']}/{loc} has no terms"
            for t in terms[loc]:
                assert t == t.strip().lower() and t
                owner = seen.setdefault(t, {}).setdefault(loc, c["live_name"])
                assert owner == c["live_name"], (
                    f"term {t!r} shared by {owner} and {c['live_name']} in {loc}"
                )


def test_intents_reference_real_classes_and_are_disjoint(doc: dict) -> None:
    by_id = {c["id"]: c["live_name"] for c in doc["canonical"]}
    thick = doc["intents"]["thick"]["option_ids"]
    thin = doc["intents"]["thin"]["option_ids"]
    assert set(thick) <= set(by_id) and set(thin) <= set(by_id)
    assert not set(thick) & set(thin)
    assert sorted(by_id[i] for i in thick) == [
        "Bulky", "Chunky", "Super Bulky", "Super Chunky",
    ]
    assert sorted(by_id[i] for i in thin) == [
        "Fingering", "Lace", "Light Fingering",
    ]
    for intent in ("thick", "thin"):
        terms = doc["intents"][intent]["terms"]
        assert set(terms) == set(LOCALES)
        for loc in LOCALES:
            assert terms[loc]


def test_intent_terms_do_not_collide_with_class_terms(doc: dict) -> None:
    for loc in LOCALES:
        class_terms = {
            t for c in doc["canonical"] for t in c["terms"][loc]
        }
        for intent in ("thick", "thin"):
            overlap = class_terms & set(doc["intents"][intent]["terms"][loc])
            assert not overlap, f"{loc}: {overlap}"


def test_numeric_axes_structure(doc: dict) -> None:
    all_ids: set[str] = set()
    for c in doc["canonical"]:
        all_ids.add(c["id"])
    for intent in doc["intents"].values():
        all_ids.update(intent["option_ids"])

    needle = doc["numeric_axes"]["needle_size_mm"]["options"]
    assert needle
    for o in needle:
        assert HEX32.match(o["id"]) and o["id"] not in all_ids
        all_ids.add(o["id"])
        lo, hi = o["mm"]
        assert 0.1 <= lo <= hi <= 40.0, o
        assert re.search(r"mm", o["live_name"], re.I)
    assert any(o["mm"][0] <= 4.0 <= o["mm"][1] for o in needle)

    meterage = doc["numeric_axes"]["meterage_m"]["options"]
    assert meterage
    for o in meterage:
        assert HEX32.match(o["id"]) and o["id"] not in all_ids
        all_ids.add(o["id"])
        assert isinstance(o["meters"], int) and o["meters"] > 0
    assert any(o["meters"] == 150 for o in meterage)

    bands = doc["numeric_axes"]["meterage_band_m_per_50g"]["options"]
    assert bands
    for o in bands:
        assert HEX32.match(o["id"]) and o["id"] not in all_ids
        all_ids.add(o["id"])
        lo, hi = o["m_per_50g"]
        assert 0 <= lo < hi

    for axis in doc["numeric_axes"].values():
        assert set(axis["unit_terms"]) == set(LOCALES)
        for loc in LOCALES:
            assert axis["unit_terms"][loc], f"{loc} unit terms empty"


def test_every_query_is_answerable_by_the_dictionary(doc: dict) -> None:
    """Each verification query must expand to >=1 dictionary target via word
    terms (whole-word match), intent terms, or a numeric axis value."""
    classes_by_term = {
        loc: {t: c["id"] for c in doc["canonical"] for t in c["terms"][loc]}
        for loc in LOCALES
    }
    intent_terms = {
        loc: {t: name for name, body in doc["intents"].items()
              for t in body["terms"][loc]}
        for loc in LOCALES
    }
    needle = doc["numeric_axes"]["needle_size_mm"]["options"]
    meterage = doc["numeric_axes"]["meterage_m"]["options"]

    for loc in LOCALES:
        queries = doc["queries"][loc]
        assert len(queries) >= 10, f"{loc}: only {len(queries)} queries"
        for entry in queries:
            q = entry["q"].lower()
            expect = entry["expect"]
            expansions: list[str] = []

            for term, cid in classes_by_term[loc].items():
                if re.search(rf"(?<!\w){re.escape(term)}(?!\w)", q):
                    expansions.append(f"class:{cid[:8]}")
            for term, name in intent_terms[loc].items():
                if re.search(rf"(?<!\w){re.escape(term)}(?!\w)", q):
                    expansions.append(f"intent:{name}")

            if "needle_mm" in expect:
                v = float(expect["needle_mm"])
                ok = [o for o in needle if o["mm"][0] <= v <= o["mm"][1]]
                assert ok, f"{loc} {q!r}: needle {v} matches nothing"
                expansions.append(f"needle:{v}")
            if "meters" in expect:
                ok = [o for o in meterage if o["meters"] == expect["meters"]]
                assert ok, f"{loc} {q!r}: meterage {expect['meters']} absent"
                expansions.append(f"meters:{expect['meters']}")

            assert expansions, f"{loc} {q!r}: no dictionary expansion"

            if "class" in expect:
                want = next(c["id"] for c in doc["canonical"]
                            if c["live_name"] == expect["class"])
                assert f"class:{want[:8]}" in expansions, (
                    f"{loc} {q!r}: expected class {expect['class']} "
                    f"not expanded ({expansions})"
                )
            if "intent" in expect:
                assert f"intent:{expect['intent']}" in expansions, (
                    f"{loc} {q!r}: expected intent not expanded ({expansions})"
                )


def test_ru_thin_thick_terms_present(doc: dict) -> None:
    ru_thick = set(doc["intents"]["thick"]["terms"]["ru-RU"])
    ru_thin = set(doc["intents"]["thin"]["terms"]["ru-RU"])
    assert {"толстая пряжа", "объемная пряжа", "объёмная пряжа"} <= ru_thick
    assert {"тонкая пряжа", "тонкая"} <= ru_thin
